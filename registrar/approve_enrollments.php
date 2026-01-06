<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

$message = '';
$messageType = '';

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

if (!$activeYear) {
    die("Error: No active school year found. Please activate a school year first.");
}

// ========== HANDLE BULK ENROLLMENT ==========
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_enroll'])) {
    $selectedStudents = isset($_POST['selected_students']) ? $_POST['selected_students'] : [];
    
    if (count($selectedStudents) > 0) {
        $conn->begin_transaction();
        
        try {
            $enrolledCount = 0;
            $errorStudents = [];
            
            foreach ($selectedStudents as $studentId) {
                $studentId = intval($studentId);
                
                // Get student's course with proper join
                $studentQuery = "SELECT 
                    u.id, 
                    u.student_number, 
                    u.year_level, 
                    u.semester,
                    sa.assigned_course_id,
                    sa.assigned_college_id
                    FROM users u
                    INNER JOIN student_applications sa ON u.student_number = sa.student_number
                    WHERE u.id = $studentId AND u.role = 'student'";
                
                $studentResult = $db->query($studentQuery);
                if (!$studentResult || $studentResult->num_rows === 0) {
                    $errorStudents[] = "Student ID $studentId not found";
                    continue;
                }
                
                $student = $studentResult->fetch_assoc();
                $courseId = $student['assigned_course_id'];
                
                if (!$courseId) {
                    $errorStudents[] = "{$student['student_number']} - No assigned course";
                    continue;
                }
                
                // Get curriculum subjects for Year 1, Semester 1
                $curriculumQuery = "SELECT curr.subject_id, s.subject_code
                    FROM curriculum curr
                    INNER JOIN subjects s ON curr.subject_id = s.id
                    WHERE curr.course_id = $courseId
                    AND curr.year_level = 1
                    AND curr.semester = 1
                    AND curr.is_active = 1";
                
                $currResult = $db->query($curriculumQuery);
                
                if ($currResult->num_rows === 0) {
                    $errorStudents[] = "{$student['student_number']} - No curriculum found for Year 1, Semester 1";
                    continue;
                }
                
                $enrollmentSuccess = true;
                $enrolledSubjectsCount = 0;
                
                // Create enrollments for each subject
                while ($subject = $currResult->fetch_assoc()) {
                    $subjectId = $subject['subject_id'];
                    
                    // Find an available class section for this subject
                    $sectionQuery = "SELECT cs.id, cs.max_students, cs.capacity_enrolled
                        FROM class_sections cs
                        WHERE cs.subject_id = $subjectId
                        AND cs.school_year_id = {$activeYear['id']}
                        AND cs.is_active = 1
                        AND cs.capacity_enrolled < cs.max_students
                        ORDER BY cs.capacity_enrolled ASC
                        LIMIT 1";
                    
                    $sectionResult = $db->query($sectionQuery);
                    
                    if ($sectionResult && $sectionResult->num_rows > 0) {
                        $section = $sectionResult->fetch_assoc();
                        $classSectionId = $section['id'];
                        
                        // Check if already enrolled in this subject
                        $checkQuery = "SELECT id FROM enrollments 
                            WHERE student_id = $studentId 
                            AND class_section_id = $classSectionId";
                        $checkResult = $db->query($checkQuery);
                        
                        if ($checkResult->num_rows === 0) {
                            // Create enrollment
                            $enrollQuery = "INSERT INTO enrollments 
                                (student_id, class_section_id, enrollment_date, status, 
                                 enrollment_type, is_approved, approved_by, approved_at)
                                VALUES 
                                ($studentId, $classSectionId, CURDATE(), 'enrolled', 
                                 'regular', 1, {$user['id']}, NOW())";
                            
                            if ($db->query($enrollQuery)) {
                                // Update class section capacity
                                $updateCapacity = "UPDATE class_sections 
                                    SET capacity_enrolled = capacity_enrolled + 1 
                                    WHERE id = $classSectionId";
                                $db->query($updateCapacity);
                                $enrolledSubjectsCount++;
                            } else {
                                $enrollmentSuccess = false;
                                $errorStudents[] = "{$student['student_number']} - Failed to enroll in {$subject['subject_code']}";
                            }
                        } else {
                            $enrolledSubjectsCount++; // Already enrolled
                        }
                    } else {
                        $enrollmentSuccess = false;
                        $errorStudents[] = "{$student['student_number']} - No available section for {$subject['subject_code']}";
                    }
                }
                
                if ($enrollmentSuccess && $enrolledSubjectsCount > 0) {
                    // Update student year level and semester if they're 0
                    $updateUserQuery = "UPDATE users SET
                        year_level = CASE WHEN year_level = 0 THEN 1 ELSE year_level END,
                        semester = CASE WHEN semester = 0 THEN 1 ELSE semester END
                        WHERE id = $studentId";
                    $db->query($updateUserQuery);
                    
                    // Calculate total units
                    $totalUnitsQuery = "SELECT SUM(s.units) as total_units
                        FROM enrollments e
                        INNER JOIN class_sections cs ON e.class_section_id = cs.id
                        INNER JOIN subjects s ON cs.subject_id = s.id
                        WHERE e.student_id = $studentId
                        AND cs.school_year_id = {$activeYear['id']}
                        AND e.status = 'enrolled'
                        AND e.is_approved = 1";
                    
                    $unitsResult = $db->query($totalUnitsQuery);
                    $unitsData = $unitsResult->fetch_assoc();
                    $totalUnits = $unitsData['total_units'] ?? 0;
                    
                    // Update student academic status
                    $updateStatusQuery = "UPDATE student_academic_status SET
                        is_enrolled = 1,
                        total_units_enrolled = $totalUnits,
                        enrollment_date = CURDATE(),
                        current_year_level = 1,
                        current_semester = 1
                        WHERE student_id = $studentId
                        AND school_year_id = {$activeYear['id']}";
                    
                    $db->query($updateStatusQuery);
                    
                    $enrolledCount++;
                    logAction('Enrolled New Student', 'enrollments', $studentId, null, [
                        'units' => $totalUnits,
                        'subjects' => $enrolledSubjectsCount
                    ]);
                }
            }
            
            $conn->commit();
            
            if ($enrolledCount > 0) {
                $message = "✅ Successfully enrolled $enrolledCount student(s)!";
                if (count($errorStudents) > 0) {
                    $message .= "<br><br>⚠️ Partial errors:<br>" . implode("<br>", array_slice($errorStudents, 0, 10));
                    if (count($errorStudents) > 10) {
                        $message .= "<br>... and " . (count($errorStudents) - 10) . " more errors";
                    }
                }
                $messageType = 'success';
            } else {
                $message = "❌ No students were enrolled. Errors:<br>" . implode("<br>", array_slice($errorStudents, 0, 10));
                if (count($errorStudents) > 10) {
                    $message .= "<br>... and " . (count($errorStudents) - 10) . " more errors";
                }
                $messageType = 'error';
            }
            
        } catch (Exception $e) {
            $conn->rollback();
            $message = '❌ Error enrolling students: ' . $e->getMessage();
            $messageType = 'error';
        }
    } else {
        $message = '⚠️ Please select at least one student to enroll.';
        $messageType = 'error';
    }
}

// ========== HANDLE SINGLE STUDENT ENROLLMENT ==========
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enroll_single'])) {
    $studentId = intval($_POST['student_id']);
    
    $conn->begin_transaction();
    
    try {
        // Get student's course with proper join
        $studentQuery = "SELECT 
            u.id, 
            u.student_number, 
            u.year_level, 
            u.semester,
            sa.assigned_course_id,
            sa.assigned_college_id
            FROM users u
            INNER JOIN student_applications sa ON u.student_number = sa.student_number
            WHERE u.id = $studentId AND u.role = 'student'";
        
        $studentResult = $db->query($studentQuery);
        
        if (!$studentResult || $studentResult->num_rows === 0) {
            throw new Exception("Student not found");
        }
        
        $student = $studentResult->fetch_assoc();
        $courseId = $student['assigned_course_id'];
        
        if (!$courseId) {
            throw new Exception("Student has no assigned course. Please contact the Dean's office.");
        }
        
        // Get curriculum subjects
        $curriculumQuery = "SELECT curr.subject_id, s.subject_code
            FROM curriculum curr
            INNER JOIN subjects s ON curr.subject_id = s.id
            WHERE curr.course_id = $courseId
            AND curr.year_level = 1
            AND curr.semester = 1
            AND curr.is_active = 1";
        
        $currResult = $db->query($curriculumQuery);
        
        if ($currResult->num_rows === 0) {
            throw new Exception("No curriculum found for Year 1, Semester 1");
        }
        
        $enrolledSubjects = 0;
        
        while ($subject = $currResult->fetch_assoc()) {
            $subjectId = $subject['subject_id'];
            
            // Find available class section
            $sectionQuery = "SELECT cs.id
                FROM class_sections cs
                WHERE cs.subject_id = $subjectId
                AND cs.school_year_id = {$activeYear['id']}
                AND cs.is_active = 1
                AND cs.capacity_enrolled < cs.max_students
                ORDER BY cs.capacity_enrolled ASC
                LIMIT 1";
            
            $sectionResult = $db->query($sectionQuery);
            
            if ($sectionResult && $sectionResult->num_rows > 0) {
                $section = $sectionResult->fetch_assoc();
                $classSectionId = $section['id'];
                
                // Check if already enrolled
                $checkQuery = "SELECT id FROM enrollments 
                    WHERE student_id = $studentId 
                    AND class_section_id = $classSectionId";
                $checkResult = $db->query($checkQuery);
                
                if ($checkResult->num_rows === 0) {
                    // Create enrollment
                    $enrollQuery = "INSERT INTO enrollments 
                        (student_id, class_section_id, enrollment_date, status, 
                         enrollment_type, is_approved, approved_by, approved_at)
                        VALUES 
                        ($studentId, $classSectionId, CURDATE(), 'enrolled', 
                         'regular', 1, {$user['id']}, NOW())";
                    
                    if ($db->query($enrollQuery)) {
                        $updateCapacity = "UPDATE class_sections 
                            SET capacity_enrolled = capacity_enrolled + 1 
                            WHERE id = $classSectionId";
                        $db->query($updateCapacity);
                        $enrolledSubjects++;
                    }
                } else {
                    $enrolledSubjects++; // Already enrolled
                }
            }
        }
        
        if ($enrolledSubjects > 0) {
            // Update student year level and semester if they're 0
            $updateUserQuery = "UPDATE users SET
                year_level = CASE WHEN year_level = 0 THEN 1 ELSE year_level END,
                semester = CASE WHEN semester = 0 THEN 1 ELSE semester END
                WHERE id = $studentId";
            $db->query($updateUserQuery);
            
            // Update academic status
            $totalUnitsQuery = "SELECT SUM(s.units) as total_units
                FROM enrollments e
                INNER JOIN class_sections cs ON e.class_section_id = cs.id
                INNER JOIN subjects s ON cs.subject_id = s.id
                WHERE e.student_id = $studentId
                AND cs.school_year_id = {$activeYear['id']}
                AND e.status = 'enrolled'
                AND e.is_approved = 1";
            
            $unitsResult = $db->query($totalUnitsQuery);
            $unitsData = $unitsResult->fetch_assoc();
            $totalUnits = $unitsData['total_units'] ?? 0;
            
            $updateStatusQuery = "UPDATE student_academic_status SET
                is_enrolled = 1,
                total_units_enrolled = $totalUnits,
                enrollment_date = CURDATE(),
                current_year_level = 1,
                current_semester = 1
                WHERE student_id = $studentId
                AND school_year_id = {$activeYear['id']}";
            
            $db->query($updateStatusQuery);
            
            $conn->commit();
            $message = "✅ Student enrolled successfully in $enrolledSubjects subject(s) ($totalUnits units)!";
            $messageType = 'success';
            logAction('Enrolled New Student', 'enrollments', $studentId, null, [
                'units' => $totalUnits,
                'subjects' => $enrolledSubjects
            ]);
        } else {
            throw new Exception("No available class sections found for curriculum subjects");
        }
        
    } catch (Exception $e) {
        $conn->rollback();
        $message = '❌ Error enrolling student: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// ========== GET FILTERS ==========
$collegeFilter = isset($_GET['college']) ? intval($_GET['college']) : 0;
$courseFilter = isset($_GET['course']) ? intval($_GET['course']) : 0;
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';

// ========== BUILD WHERE CLAUSE ==========
$whereClause = "WHERE u.role = 'student' 
    AND sas.is_enrolled = 0 
    AND sas.curriculum_assigned = 1 
    AND sas.school_year_id = {$activeYear['id']}";

if ($collegeFilter > 0) {
    $whereClause .= " AND u.college_id = $collegeFilter";
}

if ($courseFilter > 0) {
    $whereClause .= " AND sa.assigned_course_id = $courseFilter";
}

if ($searchQuery) {
    $searchEscaped = $db->escape($searchQuery);
    $whereClause .= " AND (u.student_number LIKE '%$searchEscaped%' 
        OR u.first_name LIKE '%$searchEscaped%' 
        OR u.last_name LIKE '%$searchEscaped%')";
}

// ========== GET NEWLY MIGRATED STUDENTS ==========
$studentsQuery = "SELECT 
    u.id as student_id,
    u.student_number,
    CONCAT(u.first_name, ' ', u.last_name) as student_name,
    u.email,
    u.school_email,
    u.year_level,
    u.semester,
    u.created_at as migration_date,
    col.college_name,
    col.college_code,
    c.course_code,
    c.course_name,
    c.id as course_id,
    sa.general_average,
    sas.curriculum_assigned,
    (SELECT COUNT(*) FROM curriculum curr 
     WHERE curr.course_id = c.id 
     AND curr.year_level = 1 
     AND curr.semester = 1 
     AND curr.is_active = 1) as subjects_count,
    (SELECT SUM(s.units) FROM curriculum curr
     INNER JOIN subjects s ON curr.subject_id = s.id
     WHERE curr.course_id = c.id 
     AND curr.year_level = 1 
     AND curr.semester = 1 
     AND curr.is_active = 1) as total_units
    FROM users u
    INNER JOIN student_academic_status sas ON u.id = sas.student_id
    LEFT JOIN colleges col ON u.college_id = col.id
    INNER JOIN student_applications sa ON u.student_number = sa.student_number
    LEFT JOIN courses c ON sa.assigned_course_id = c.id
    $whereClause
    ORDER BY u.created_at DESC";

$studentsResult = $db->query($studentsQuery);

// ========== GET COLLEGES FOR FILTER ==========
$collegesQuery = "SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name";
$collegesResult = $db->query($collegesQuery);
$colleges = [];
while ($row = $collegesResult->fetch_assoc()) {
    $colleges[] = $row;
}

// ========== GET COURSES FOR FILTER ==========
$coursesQuery = "SELECT id, course_code, course_name, college_id FROM courses WHERE is_active = 1 ORDER BY course_name";
$coursesResult = $db->query($coursesQuery);
$courses = [];
while ($row = $coursesResult->fetch_assoc()) {
    $courses[] = $row;
}

// ========== GET STATISTICS ==========
$pendingCountQuery = "SELECT COUNT(DISTINCT u.id) as count
    FROM users u
    INNER JOIN student_academic_status sas ON u.id = sas.student_id
    WHERE u.role = 'student'
    AND sas.is_enrolled = 0
    AND sas.curriculum_assigned = 1
    AND sas.school_year_id = {$activeYear['id']}";
$pendingResult = $db->query($pendingCountQuery);
$pendingCount = $pendingResult->fetch_assoc()['count'];

$enrolledCountQuery = "SELECT COUNT(DISTINCT u.id) as count
    FROM users u
    INNER JOIN student_academic_status sas ON u.id = sas.student_id
    WHERE u.role = 'student'
    AND sas.is_enrolled = 1
    AND sas.school_year_id = {$activeYear['id']}";
$enrolledResult = $db->query($enrolledCountQuery);
$enrolledCount = $enrolledResult->fetch_assoc()['count'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Approve New Student Enrollments - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }        
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }        
        .navbar { background: linear-gradient(135deg, #16a085 0%, #138d75 100%); color: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }        
        .navbar h1 { font-size: 20px; }        
        .navbar-right a { background: rgba(255,255,255,0.2); color: white; padding: 8px 20px; border-radius: 5px; text-decoration: none; transition: background 0.3s; }        
        .navbar-right a:hover { background: rgba(255,255,255,0.3); }        
        .container { max-width: 1400px; margin: 30px auto; padding: 0 30px; }        
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }        
        .page-header { margin-bottom: 30px; }        
        .page-title { font-size: 28px; color: #333; margin-bottom: 10px; }        
        .page-subtitle { color: #666; font-size: 14px; }        
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; font-size: 14px; line-height: 1.6; }        
        .alert-success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }        
        .alert-error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }        
        .info-box { background: #e7f3ff; border-left: 4px solid #2196F3; padding: 15px; margin-bottom: 20px; border-radius: 5px; }        
        .info-box h4 { margin-bottom: 10px; color: #0c5460; }        
        .info-box ul { margin-left: 20px; color: #0c5460; }        
        .info-box li { margin-bottom: 5px; }        
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-bottom: 30px; }        
        .stat-card { padding: 20px; border-radius: 8px; text-align: center; color: white; }        
        .stat-card.pending { background: linear-gradient(135deg, #f39c12 0%, #e67e22 100%); }        
        .stat-card.enrolled { background: linear-gradient(135deg, #27ae60 0%, #229954 100%); }        
        .stat-label { font-size: 12px; opacity: 0.9; text-transform: uppercase; margin-bottom: 5px; }        
        .stat-value { font-size: 36px; font-weight: bold; }        
        .filter-section { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 20px; }        
        .filter-group { display: flex; flex-direction: column; }        
        .filter-group label { font-size: 12px; font-weight: 600; margin-bottom: 5px; color: #666; }        
        .filter-group select,
        .filter-group input { padding: 10px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; }        
        .filter-group select:focus,
        .filter-group input:focus { outline: none; border-color: #16a085; }        
        .btn { padding: 10px 20px; border-radius: 5px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; transition: all 0.3s; text-decoration: none; display: inline-block; }        
        .btn-primary { background-color: #16a085; color: white; }        
        .btn-primary:hover { background-color: #138d75; }        
        .btn-success { background-color: #27ae60; color: white; }        
        .btn-success:hover { background-color: #229954; }        
        .btn-warning { background-color: #f39c12; color: white; }        
        .btn-warning:hover { background-color: #e67e22; }        
        .btn-sm { padding: 6px 12px; font-size: 12px; }        
        .bulk-actions { display: flex; gap: 10px; align-items: center; margin-bottom: 20px; padding: 15px; background: #f8f9fa; border-radius: 8px; flex-wrap: wrap; }        
        .bulk-actions-left { display: flex; gap: 10px; flex: 1; }        
        .selected-count { flex: 1; text-align: center; color: #666; font-weight: 600; }        
        .students-grid { display: grid; gap: 20px; }        
        .student-card { border: 2px solid #e0e0e0; border-radius: 10px; padding: 20px; transition: all 0.3s; position: relative; }        
        .student-card:hover { border-color: #16a085; box-shadow: 0 4px 12px rgba(0,0,0,0.1); }        
        .card-header { display: flex; justify-content: space-between; align-items: start; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #f0f0f0; }        
        .student-info { flex: 1; }        
        .student-name { font-size: 20px; font-weight: 600; color: #333; margin-bottom: 5px; }        
        .student-number { color: #666; font-size: 14px; }        
        .student-checkbox { margin-top: 5px; }        
        .student-checkbox input { width: 20px; height: 20px; cursor: pointer; }        
        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 20px; }        
        .info-item { padding: 12px; background: #f8f9fa; border-radius: 5px; border-left: 3px solid #16a085; }        
        .info-label { font-size: 11px; color: #666; text-transform: uppercase; margin-bottom: 5px; font-weight: 600; }        
        .info-value { font-size: 14px; color: #333; font-weight: 500; }        
        .curriculum-badge { display: inline-block; padding: 6px 12px; border-radius: 20px; font-size: 12px; font-weight: 600; background: #d4edda; color: #155724; }        
        .card-actions { display: flex; gap: 10px; justify-content: flex-end; }        
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); overflow-y: auto; }        
        .modal-content { background-color: white; margin: 2% auto; padding: 0; border-radius: 10px; width: 95%; max-width: 1200px; max-height: 90vh; display: flex; flex-direction: column; }        
        .modal-header { background: linear-gradient(135deg, #16a085 0%, #138d75 100%); color: white; padding: 20px 30px; border-radius: 10px 10px 0 0; display: flex; justify-content: space-between; align-items: center; flex-shrink: 0; }        
        .close-btn { font-size: 28px; font-weight: bold; color: white; cursor: pointer; background: none; border: none; }        
        .close-btn:hover { opacity: 0.8; }        
        .modal-body { padding: 30px; overflow-y: auto; flex: 1; }        
        .modal-split { display: grid; grid-template-columns: 1fr 1fr; gap: 30px; }        
        .modal-section { border: 1px solid #e0e0e0; border-radius: 8px; padding: 20px; }        
        .modal-section h3 { color: #16a085; margin-bottom: 15px; padding-bottom: 10px; border-bottom: 2px solid #16a085; font-size: 18px; }        
        .subjects-table { width: 100%; border-collapse: collapse; margin-top: 15px; }        
        .subjects-table th { background-color: #f8f9fa; padding: 10px; text-align: left; font-size: 12px; color: #666; font-weight: 600; border-bottom: 2px solid #dee2e6; }        
        .subjects-table td { padding: 10px; border-bottom: 1px solid #f0f0f0; font-size: 13px; }        
        .curriculum-tree { margin-top: 15px; }        
        .year-section { margin-bottom: 20px; }        
        .year-header { background: #e7f3ff; padding: 10px 15px; border-left: 4px solid #2196F3; border-radius: 5px; font-weight: 600; color: #0c5460; margin-bottom: 10px; }        
        .semester-group { margin-left: 20px; margin-bottom: 15px; }        
        .semester-header { font-weight: 600; color: #666; margin-bottom: 8px; font-size: 14px; }        
        .subject-item { padding: 8px 12px; background: #f8f9fa; border-radius: 5px; margin-bottom: 5px; display: flex; justify-content: space-between; align-items: center; font-size: 13px; }        
        .subject-item.current { background: #d4edda; border-left: 3px solid #27ae60; }        
        .subject-code { font-weight: 600; color: #333; }        
        .subject-units { color: #666; font-size: 12px; }        
        .modal-footer { padding: 20px 30px; border-top: 1px solid #e0e0e0; display: flex; justify-content: flex-end; gap: 10px; flex-shrink: 0; }        
        .no-data { text-align: center; padding: 60px 20px; color: #999; }        
        .no-data-icon { font-size: 80px; margin-bottom: 20px; }        
        @media (max-width: 1024px) {
            .modal-split { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <h1>📋 Approve New Student Enrollments</h1>
        <div class="navbar-right">
            <a href="dashboard.php">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">New Student Enrollment Approval</h1>
                <p class="page-subtitle">
                    <?php if ($activeYear): ?>
                        <?php echo $activeYear['year_name']; ?> - <?php echo $activeYear['semester']; ?>
                    <?php endif; ?>
                </p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <div class="info-box">
                <h4>📌 About This Page:</h4>
                <ul>
                    <li>This page shows <strong>newly migrated students</strong> who need their first enrollment approval</li>
                    <li>Students shown here have been migrated by the Dean and have auto-assigned curriculum</li>
                    <li>Click <strong>"View Details"</strong> to see their Year 1, Semester 1 subjects and complete curriculum</li>
                    <li>Use checkboxes to select multiple students for <strong>bulk enrollment</strong></li>
                    <li>Once enrolled, students will be able to access their subjects and print their COR</li>
                </ul>
            </div>
            
            <div class="stats-grid">
                <div class="stat-card pending">
                    <div class="stat-label">Pending Enrollment</div>
                    <div class="stat-value"><?php echo $pendingCount; ?></div>
                </div>
                <div class="stat-card enrolled">
                    <div class="stat-label">Already Enrolled</div>
                    <div class="stat-value"><?php echo $enrolledCount; ?></div>
                </div>
            </div>
        </div>
        
        <!-- Filters -->
        <div class="section">
            <form method="GET" action="">
                <div class="filter-section">
                    <div class="filter-group">
                        <label>College:</label>
                        <select name="college" onchange="this.form.submit()">
                            <option value="0">All Colleges</option>
                            <?php foreach ($colleges as $college): ?>
                                <option value="<?php echo $college['id']; ?>" <?php echo $collegeFilter == $college['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($college['college_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Course:</label>
                        <select name="course" onchange="this.form.submit()">
                            <option value="0">All Courses</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?php echo $course['id']; ?>" <?php echo $courseFilter == $course['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label>Search:</label>
                        <input type="text" name="search" placeholder="Student number or name" 
                               value="<?php echo htmlspecialchars($searchQuery); ?>">
                    </div>
                    
                    <div class="filter-actions">
                        <button type="submit" class="btn btn-primary">Filter</button>
                        <a href="approve_enrollments.php" class="btn btn-warning">Clear</a>
                    </div>
                </div>
            </form>
        </div>
        
        <?php if ($studentsResult->num_rows > 0): ?>
        <!-- Bulk Actions -->
        <form method="POST" action="" id="bulkEnrollForm">
            <div class="section">
                <div class="bulk-actions">
                    <div class="bulk-actions-left">
                        <button type="button" onclick="selectAll()" class="btn btn-primary btn-sm">
                            ☑️ Select All
                        </button>
                        <button type="button" onclick="deselectAll()" class="btn btn-warning btn-sm">
                            ☐ Deselect All
                        </button>
                    </div>
                    <div class="selected-count">
                        <span id="selectedCount">0</span> student(s) selected
                    </div>
                    <button type="submit" name="bulk_enroll" class="btn btn-success" 
                            onclick="return confirm('Are you sure you want to enroll the selected students?\n\nThis will:\n- Create enrollments for all Year 1, Semester 1 subjects\n- Assign them to available class sections\n- Update their enrollment status')">
                        ✅ Enroll Selected Students
                    </button>
                </div>
            </div>
            
            <!-- Students Grid -->
            <div class="students-grid">
                <?php while ($student = $studentsResult->fetch_assoc()): ?>
                    <div class="student-card">
                        <div class="card-header">
                            <div class="student-info">
                                <div class="student-name"><?php echo htmlspecialchars($student['student_name']); ?></div>
                                <div class="student-number"><?php echo htmlspecialchars($student['student_number']); ?></div>
                            </div>
                            
                            <div class="student-checkbox">
                                <input type="checkbox" 
                                       name="selected_students[]" 
                                       value="<?php echo $student['student_id']; ?>" 
                                       class="student-checkbox-input"
                                       onchange="updateSelectedCount()">
                            </div>
                        </div>
                        
                        <div class="info-grid">
                            <div class="info-item">
                                <div class="info-label">Email</div>
                                <div class="info-value"><?php echo htmlspecialchars($student['email']); ?></div>
                            </div>
                            
                            <div class="info-item">
                                <div class="info-label">School Email</div>
                                <div class="info-value"><?php echo htmlspecialchars($student['school_email'] ?? 'N/A'); ?></div>
                            </div>
                            
                            <div class="info-item">
                                <div class="info-label">College</div>
                                <div class="info-value"><?php echo htmlspecialchars($student['college_code']); ?></div>
                            </div>
                            
                            <div class="info-item">
                                <div class="info-label">Course</div>
                                <div class="info-value"><?php echo htmlspecialchars($student['course_code']); ?></div>
                            </div>
                            
                            <div class="info-item">
                                <div class="info-label">Year Level - Semester</div>
                                <div class="info-value">
                                    Year <?php echo $student['year_level'] ?: 1; ?> - Sem <?php echo $student['semester'] ?: 1; ?>
                                </div>
                            </div>
                            
                            <div class="info-item">
                                <div class="info-label">General Average</div>
                                <div class="info-value" style="color: #27ae60; font-size: 16px; font-weight: 600;">
                                    <?php echo $student['general_average'] ? number_format($student['general_average'], 2) : 'N/A'; ?>
                                </div>
                            </div>
                            
                            <div class="info-item" style="border-left-color: #27ae60;">
                                <div class="info-label">Subjects (Year 1, Sem 1)</div>
                                <div class="info-value" style="color: #27ae60; font-weight: 600;">
                                    <?php echo $student['subjects_count']; ?> subjects
                                </div>
                            </div>
                            
                            <div class="info-item" style="border-left-color: #3498db;">
                                <div class="info-label">Total Units</div>
                                <div class="info-value" style="color: #3498db; font-weight: 600;">
                                    <?php echo $student['total_units'] ?? 0; ?> units
                                </div>
                            </div>
                            
                            <div class="info-item">
                                <div class="info-label">Migration Date</div>
                                <div class="info-value"><?php echo formatDate($student['migration_date'], 'M d, Y g:i A'); ?></div>
                            </div>
                            
                            <div class="info-item" style="border-left-color: #f39c12;">
                                <div class="info-label">Curriculum Status</div>
                                <div class="info-value">
                                    <?php if ($student['curriculum_assigned']): ?>
                                        <span class="curriculum-badge">✅ Assigned</span>
                                    <?php else: ?>
                                        <span style="color: #e74c3c;">❌ Not Assigned</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        
                        <div class="card-actions">
                            <button type="button" 
                                    class="btn btn-primary btn-sm" 
                                    onclick='viewStudentDetails(<?php echo json_encode($student); ?>)'>
                                👁️ View Details
                            </button>
                            <button type="button" 
                                    class="btn btn-success btn-sm" 
                                    onclick="enrollSingleStudent(<?php echo $student['student_id']; ?>, '<?php echo addslashes($student['student_name']); ?>')">
                                ✅ Enroll Now
                            </button>
                        </div>
                    </div>
                <?php endwhile; ?>
            </div>
        </form>
        
        <?php else: ?>
        <div class="section">
            <div class="no-data">
                <div class="no-data-icon">🎓</div>
                <h3>No Pending Students</h3>
                <p>All newly migrated students have been enrolled, or there are no students awaiting enrollment approval.</p>
                <p style="margin-top: 20px;">
                    <a href="dashboard.php" class="btn btn-primary">← Back to Dashboard</a>
                </p>
            </div>
        </div>
        <?php endif; ?>
    </div>
    
    <!-- View Details Modal -->
    <div id="viewModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 id="modalStudentName">Student Details</h2>
                <button class="close-btn" onclick="closeModal()">&times;</button>
            </div>
            <div class="modal-body" id="modalBody">
                <!-- Content populated by JavaScript -->
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-warning" onclick="closeModal()">Close</button>
                <button type="button" 
                        class="btn btn-success" 
                        id="modalEnrollBtn"
                        onclick="">
                    ✅ Proceed to Enroll
                </button>
            </div>
        </div>
    </div>
    
    <!-- Single Enrollment Modal -->
    <div id="enrollModal" class="modal">
        <div class="modal-content" style="max-width: 500px;">
            <div class="modal-header">
                <h2>Confirm Enrollment</h2>
                <button class="close-btn" onclick="closeEnrollModal()">&times;</button>
            </div>
            <div class="modal-body">
                <form method="POST" action="" id="enrollSingleForm">
                    <input type="hidden" name="student_id" id="enroll_student_id">
                    
                    <p style="margin-bottom: 20px; font-size: 16px;">
                        Enroll <strong id="enroll_student_name"></strong> in all Year 1, Semester 1 subjects?
                    </p>
                    
                    <div style="background: #e7f3ff; border-left: 4px solid #2196F3; padding: 15px; border-radius: 5px; margin-bottom: 20px;">
                        <h4 style="color: #0c5460; margin-bottom: 10px;">📋 This will:</h4>
                        <ul style="margin-left: 20px; color: #0c5460; font-size: 14px; line-height: 1.8;">
                            <li>Create enrollment records for all curriculum subjects</li>
                            <li>Auto-assign the student to available class sections</li>
                            <li>Update student's enrollment status</li>
                            <li>Allow student to access their subjects and print COR</li>
                        </ul>
                    </div>
                    
                    <div style="display: flex; gap: 10px; justify-content: flex-end;">
                        <button type="button" class="btn btn-warning" onclick="closeEnrollModal()">Cancel</button>
                        <button type="submit" name="enroll_single" class="btn btn-success">
                            ✅ Confirm Enrollment
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <script>
        function updateSelectedCount() {
            const checkboxes = document.querySelectorAll('.student-checkbox-input:checked');
            document.getElementById('selectedCount').textContent = checkboxes.length;
        }
        
        function selectAll() {
            const checkboxes = document.querySelectorAll('.student-checkbox-input');
            checkboxes.forEach(cb => cb.checked = true);
            updateSelectedCount();
        }
        
        function deselectAll() {
            const checkboxes = document.querySelectorAll('.student-checkbox-input');
            checkboxes.forEach(cb => cb.checked = false);
            updateSelectedCount();
        }
        
        function viewStudentDetails(student) {
            const modal = document.getElementById('viewModal');
            const modalBody = document.getElementById('modalBody');
            const modalStudentName = document.getElementById('modalStudentName');
            const modalEnrollBtn = document.getElementById('modalEnrollBtn');
            
            modalStudentName.textContent = student.student_name + ' - Details';
            
            // Set enroll button action
            modalEnrollBtn.onclick = function() {
                enrollSingleStudent(student.student_id, student.student_name);
            };
            
            // Fetch curriculum details via AJAX
            fetch('get_student_curriculum.php?student_id=' + student.student_id + '&course_id=' + student.course_id)
                .then(response => response.json())
                .then(data => {
                    let content = `
                        <div style="background: #f8f9fa; padding: 15px; border-radius: 8px; margin-bottom: 20px;">
                            <h4 style="margin-bottom: 10px; color: #333;">📌 Student Information</h4>
                            <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px;">
                                <div><strong>Student Number:</strong> ${student.student_number}</div>
                                <div><strong>Course:</strong> ${student.course_code}</div>
                                <div><strong>Email:</strong> ${student.email}</div>
                                <div><strong>General Average:</strong> <span style="color: #27ae60; font-weight: 600;">${student.general_average || 'N/A'}</span></div>
                            </div>
                        </div>
                        
                        <div class="modal-split">
                            <!-- LEFT SIDE: Year 1, Semester 1 Subjects -->
                            <div class="modal-section">
                                <h3>📚 Year 1, Semester 1 Subjects</h3>
                                <p style="color: #666; font-size: 13px; margin-bottom: 15px;">
                                    These subjects will be enrolled for this student.
                                </p>
                    `;
                    
                    if (data.current_subjects && data.current_subjects.length > 0) {
                        content += `
                            <table class="subjects-table">
                                <thead>
                                    <tr>
                                        <th>Subject Code</th>
                                        <th>Subject Name</th>
                                        <th>Units</th>
                                    </tr>
                                </thead>
                                <tbody>
                        `;
                        
                        let totalUnits = 0;
                        data.current_subjects.forEach(subject => {
                            totalUnits += parseInt(subject.units);
                            content += `
                                <tr>
                                    <td><strong>${subject.subject_code}</strong></td>
                                    <td>${subject.subject_name}</td>
                                    <td><strong>${subject.units}</strong></td>
                                </tr>
                            `;
                        });
                        
                        content += `
                                </tbody>
                            </table>
                            <div style="background: #e7f3ff; padding: 15px; margin-top: 15px; border-radius: 5px; text-align: center;">
                                <strong style="color: #0c5460;">Total Units: ${totalUnits}</strong>
                            </div>
                        `;
                    } else {
                        content += `<p style="color: #999; text-align: center; padding: 20px;">No subjects found for Year 1, Semester 1</p>`;
                    }
                    
                    content += `
                            </div>
                            
                            <!-- RIGHT SIDE: Complete Curriculum Checklist -->
                            <div class="modal-section">
                                <h3>📋 Complete Curriculum Checklist</h3>
                                <p style="color: #666; font-size: 13px; margin-bottom: 15px;">
                                    Complete course curriculum (${student.course_code}).
                                </p>
                                <div class="curriculum-tree">
                    `;
                    
                    if (data.full_curriculum) {
                        for (let year = 1; year <= 5; year++) {
                            if (data.full_curriculum[year]) {
                                content += `
                                    <div class="year-section">
                                        <div class="year-header">Year ${year}</div>
                                `;
                                
                                [1, 2].forEach(sem => {
                                    if (data.full_curriculum[year][sem]) {
                                        content += `
                                            <div class="semester-group">
                                                <div class="semester-header">Semester ${sem}</div>
                                        `;
                                        
                                        data.full_curriculum[year][sem].forEach(subject => {
                                            const isCurrent = (year == 1 && sem == 1);
                                            content += `
                                                <div class="subject-item ${isCurrent ? 'current' : ''}">
                                                    <span class="subject-code">${subject.subject_code}</span>
                                                    <span>${subject.subject_name}</span>
                                                    <span class="subject-units">${subject.units} units</span>
                                                </div>
                                            `;
                                        });
                                        
                                        content += `</div>`;
                                    }
                                });
                                
                                content += `</div>`;
                            }
                        }
                    } else {
                        content += `<p style="color: #999; text-align: center; padding: 20px;">No curriculum data available</p>`;
                    }
                    
                    content += `
                                </div>
                            </div>
                        </div>
                    `;
                    
                    modalBody.innerHTML = content;
                })
                .catch(error => {
                    modalBody.innerHTML = '<p style="color: #e74c3c; text-align: center; padding: 40px;">Error loading curriculum data</p>';
                    console.error('Error:', error);
                });
            
            modal.style.display = 'block';
        }
        
        function closeModal() {
            document.getElementById('viewModal').style.display = 'none';
        }
        
        function enrollSingleStudent(studentId, studentName) {
            document.getElementById('enroll_student_id').value = studentId;
            document.getElementById('enroll_student_name').textContent = studentName;
            document.getElementById('enrollModal').style.display = 'block';
            closeModal();
        }
        
        function closeEnrollModal() {
            document.getElementById('enrollModal').style.display = 'none';
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const viewModal = document.getElementById('viewModal');
            const enrollModal = document.getElementById('enrollModal');
            
            if (event.target == viewModal) {
                closeModal();
            }
            if (event.target == enrollModal) {
                closeEnrollModal();
            }
        }
        
        // Initialize selected count
        updateSelectedCount();
    </script>
</body>
</html>