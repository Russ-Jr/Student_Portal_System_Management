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
    die("FATAL ERROR: No active school year found. Please go to Admin > School Years and set an active school year before managing sections.");
}

// --- PHP LOGIC HANDLERS ---

// 1. CREATE SECTION
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_section'])) {
    $collegeId = isset($_POST['college_id']) ? (int)$_POST['college_id'] : 0;
    $courseId = isset($_POST['course_id']) ? (int)$_POST['course_id'] : 0;
    $entryYear = isset($_POST['entry_year']) ? (int)$_POST['entry_year'] : 0;
    $schoolYearId = $activeYear['id'];

    $currentYearPHP = date('Y');
    $yearLevel = ($entryYear > 0) ? ($currentYearPHP - $entryYear) + 1 : 0;

    if ($collegeId <= 0 || $courseId <= 0 || $yearLevel <= 0 || $yearLevel > 6) {
        $message = "Invalid input. Please select a valid Entry Year, College, and Course.";
        $messageType = "error";
    } else {
        $courseQuery = "SELECT course_code FROM courses WHERE id = ?";
        $courseStmt = $conn->prepare($courseQuery);
        $courseStmt->bind_param("i", $courseId);
        $courseStmt->execute();
        $courseData = $courseStmt->get_result()->fetch_assoc();
        $courseStmt->close();

        if ($courseData) {
            $courseCode = $courseData['course_code'];
            
            // Auto-calculate section number
            $nextSectionQuery = "SELECT COUNT(*) + 1 as next_section FROM course_sections WHERE course_id = ? AND year_level = ? AND school_year_id = ?";
            $nextStmt = $conn->prepare($nextSectionQuery);
            $nextStmt->bind_param("iii", $courseId, $yearLevel, $schoolYearId);
            $nextStmt->execute();
            $nextSectionData = $nextStmt->get_result()->fetch_assoc();
            $nextStmt->close();
            $sectionNumber = $nextSectionData['next_section'];

            $sectionCode = $courseCode . ' ' . $yearLevel . '-' . $sectionNumber;
            $sectionName = $courseCode . ' Year ' . $yearLevel . ' Section ' . $sectionNumber;

            $insertSql = "INSERT INTO course_sections (course_id, college_id, section_code, section_name, year_level, max_students, current_enrolled, school_year_id, is_active) VALUES (?, ?, ?, ?, ?, 45, 0, ?, 1)";
            $insertStmt = $conn->prepare($insertSql);
            $insertStmt->bind_param("iissii", $courseId, $collegeId, $sectionCode, $sectionName, $yearLevel, $schoolYearId);

            if ($insertStmt->execute()) {
                logAudit($conn, $_SESSION['user_id'], 'Created Course Section', 'course_sections', $conn->insert_id, null, json_encode(['section_code' => $sectionCode]));
                $message = "Section {$sectionCode} (Year Level {$yearLevel}) created successfully!";
                $messageType = "success";
            } else {
                $message = ($conn->errno == 1062) ? "Failed to create section: Section '{$sectionCode}' already exists." : "Failed to create section: " . $conn->error;
                $messageType = "error";
            }
            $insertStmt->close();
        } else {
            $message = "Course not found.";
            $messageType = "error";
        }
    }
}

// 2. UPDATE SECTION
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_section'])) {
    $sectionId = (int)$_POST['section_id'];
    $sectionName = sanitize($_POST['section_name']);
    $maxStudents = (int)$_POST['max_students'];
    $isActive = isset($_POST['is_active']) ? 1 : 0;

    $enrolledCountQuery = "SELECT section_code, current_enrolled FROM course_sections WHERE id = ?";
    $countStmt = $conn->prepare($enrolledCountQuery);
    $countStmt->bind_param("i", $sectionId);
    $countStmt->execute();
    $sectionData = $countStmt->get_result()->fetch_assoc();
    $countStmt->close();

    $currentEnrolledQuery = "SELECT COUNT(*) as count FROM users WHERE course_section = ? AND is_active = 1";
    $currentEnrolledStmt = $conn->prepare($currentEnrolledQuery);
    $currentEnrolledStmt->bind_param("s", $sectionData['section_code']);
    $currentEnrolledStmt->execute();
    $realCount = $currentEnrolledStmt->get_result()->fetch_assoc()['count'];
    $currentEnrolledStmt->close();

    if ($maxStudents < $realCount) {
        $message = "Cannot reduce max students below the number currently enrolled ($realCount).";
        $messageType = "error";
    } else {
        $updateSql = "UPDATE course_sections SET section_name = ?, max_students = ?, is_active = ? WHERE id = ?";
        $updateStmt = $conn->prepare($updateSql);
        $updateStmt->bind_param("siii", $sectionName, $maxStudents, $isActive, $sectionId);

        if ($updateStmt->execute()) {
            logAudit($conn, $_SESSION['user_id'], 'Updated Course Section', 'course_sections', $sectionId, null, json_encode(['section_name' => $sectionName]));
            $message = "Section updated successfully!";
            $messageType = "success";
        } else {
            $message = "Failed to update section.";
            $messageType = "error";
        }
        $updateStmt->close();
    }
}

// 3. DELETE SECTION
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_section'])) {
    $sectionId = (int)$_POST['section_id'];
    
    $checkUsersQuery = "SELECT COUNT(*) AS count FROM users u 
                        JOIN course_sections cs ON u.course_section = cs.section_code 
                        WHERE cs.id = ? AND u.is_active = 1";
    $checkUsersStmt = $conn->prepare($checkUsersQuery);
    $checkUsersStmt->bind_param("i", $sectionId);
    $checkUsersStmt->execute();
    $studentCount = $checkUsersStmt->get_result()->fetch_assoc()['count'];
    $checkUsersStmt->close();

    if ($studentCount > 0) {
        $message = "Cannot delete section with assigned students ($studentCount). Please remove or transfer them first.";
        $messageType = "error";
    } else {
        $deleteSql = "DELETE FROM course_sections WHERE id = ?";
        $deleteStmt = $conn->prepare($deleteSql);
        $deleteStmt->bind_param("i", $sectionId);

        if ($deleteStmt->execute()) {
            logAudit($conn, $_SESSION['user_id'], 'Deleted Course Section', 'course_sections', $sectionId, null, null);
            $message = "Section deleted successfully!";
            $messageType = "success";
        } else {
            $message = "Failed to delete section.";
            $messageType = "error";
        }
        $deleteStmt->close();
    }
}

// 4. UNASSIGN STUDENTS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unassign_students'])) {
    $selectedStudents = isset($_POST['selected_students_transfer']) ? $_POST['selected_students_transfer'] : [];

    if (empty($selectedStudents)) {
        $message = "No students selected for removal.";
        $messageType = "error";
    } else {
        $unassignedCount = 0;
        $conn->begin_transaction();
        try {
            foreach ($selectedStudents as $studentId) {
                $updateUserQuery = "UPDATE users SET course_section = NULL WHERE id = ?";
                $stmt = $conn->prepare($updateUserQuery);
                $stmt->bind_param("i", $studentId);
                $stmt->execute();
                $stmt->close();

                $updateStatusQuery = "UPDATE student_academic_status SET course_section = NULL WHERE student_id = ?";
                $stmt2 = $conn->prepare($updateStatusQuery);
                $stmt2->bind_param("i", $studentId);
                $stmt2->execute();
                $stmt2->close();

                $updateAppQuery = "UPDATE student_applications SET assigned_section = NULL WHERE student_number = (SELECT student_number FROM users WHERE id = ?)";
                $stmt3 = $conn->prepare($updateAppQuery);
                $stmt3->bind_param("i", $studentId);
                $stmt3->execute();
                $stmt3->close();

                logAudit($conn, $_SESSION['user_id'], 'Unassigned Student from Section', 'users', $studentId, null, json_encode(['section' => 'NULL']));
                $unassignedCount++;
            }
            
            $recalcQuery = "UPDATE course_sections cs SET current_enrolled = (SELECT COUNT(*) FROM users u WHERE u.course_section = cs.section_code AND u.is_active = 1) WHERE cs.school_year_id = ?";
            $recalcStmt = $conn->prepare($recalcQuery);
            $recalcStmt->bind_param("i", $activeYear['id']);
            $recalcStmt->execute();
            $recalcStmt->close();

            $conn->commit();
            $message = "Successfully removed {$unassignedCount} student(s) from their sections!";
            $messageType = "success";
        } catch (Exception $e) {
            $conn->rollback();
            $message = "Error unassigning students: " . $e->getMessage();
            $messageType = "error";
        }
    }
}

// 5. TRANSFER STUDENTS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['transfer_students'])) {
    $selectedStudents = isset($_POST['selected_students_transfer']) ? $_POST['selected_students_transfer'] : [];
    $targetSectionId = isset($_POST['target_section_id']) ? (int)$_POST['target_section_id'] : 0;

    if (empty($selectedStudents)) {
        $message = "No students selected for transfer.";
        $messageType = "error";
    } elseif ($targetSectionId <= 0) {
        $message = "Please select a valid target section.";
        $messageType = "error";
    } else {
        $targetSectionQuery = "SELECT cs.section_code, cs.max_students, (SELECT COUNT(*) FROM users WHERE course_section = cs.section_code AND is_active = 1) as current_enrolled FROM course_sections cs WHERE cs.id = ?";
        $targetStmt = $conn->prepare($targetSectionQuery);
        $targetStmt->bind_param("i", $targetSectionId);
        $targetStmt->execute();
        $targetSection = $targetStmt->get_result()->fetch_assoc();
        $targetStmt->close();

        if (!$targetSection) {
            $message = "Target section not found.";
            $messageType = "error";
        } else {
            $availableSlots = $targetSection['max_students'] - $targetSection['current_enrolled'];

            if (count($selectedStudents) > $availableSlots) {
                $message = "Cannot transfer " . count($selectedStudents) . " students. Only {$availableSlots} slot(s) available in " . $targetSection['section_code'];
                $messageType = "error";
            } else {
                $transferredCount = 0;
                $conn->begin_transaction();
                try {
                    foreach ($selectedStudents as $studentId) {
                        assignStudentToSection($conn, (int)$studentId, $targetSection['section_code']);
                        logAudit($conn, $_SESSION['user_id'], 'Transferred Student', 'users', $studentId, null, json_encode(['new_section' => $targetSection['section_code']]));
                        $transferredCount++;
                    }

                    $recalcQuery = "UPDATE course_sections cs SET current_enrolled = (SELECT COUNT(*) FROM users u WHERE u.course_section = cs.section_code AND u.is_active = 1) WHERE cs.school_year_id = ?";
                    $recalcStmt = $conn->prepare($recalcQuery);
                    $recalcStmt->bind_param("i", $activeYear['id']);
                    $recalcStmt->execute();
                    $recalcStmt->close();

                    $conn->commit();
                    $message = "Successfully transferred {$transferredCount} student(s) to {$targetSection['section_code']}!";
                    $messageType = "success";
                } catch (Exception $e) {
                    $conn->rollback();
                    $message = "Error transferring students: " . $e->getMessage();
                    $messageType = "error";
                }
            }
        }
    }
}

// 6. ASSIGN STUDENTS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_students_manual'])) {
    $sectionId = (int)$_POST['section_id'];
    $selectedStudents = isset($_POST['selected_students']) ? $_POST['selected_students'] : [];

    if (empty($selectedStudents)) {
        $message = "No students selected to assign.";
        $messageType = "error";
    } else {
        $sectionQuery = "SELECT cs.id, cs.section_code, cs.max_students, (SELECT COUNT(*) FROM users WHERE course_section = cs.section_code AND is_active = 1) as current_enrolled FROM course_sections cs WHERE cs.id = ?";
        $sectionStmt = $conn->prepare($sectionQuery);
        $sectionStmt->bind_param("i", $sectionId);
        $sectionStmt->execute();
        $section = $sectionStmt->get_result()->fetch_assoc();
        $sectionStmt->close();

        if (!$section) {
            $message = "Section not found.";
            $messageType = "error";
        } else {
            $availableSlots = $section['max_students'] - $section['current_enrolled'];

            if (count($selectedStudents) > $availableSlots) {
                $message = "Cannot assign " . count($selectedStudents) . " students. Only {$availableSlots} slot(s) available.";
                $messageType = "error";
            } else {
                $assignedCount = 0;
                $conn->begin_transaction();
                try {
                    foreach ($selectedStudents as $studentId) {
                        assignStudentToSection($conn, (int)$studentId, $section['section_code']);
                        logAudit($conn, $_SESSION['user_id'], 'Assigned Student to Section', 'users', $studentId, null, json_encode(['section' => $section['section_code']]));
                        $assignedCount++;
                    }

                    $recalcQuery = "UPDATE course_sections cs SET current_enrolled = (SELECT COUNT(*) FROM users u WHERE u.course_section = cs.section_code AND u.is_active = 1) WHERE cs.school_year_id = ?";
                    $recalcStmt = $conn->prepare($recalcQuery);
                    $recalcStmt->bind_param("i", $activeYear['id']);
                    $recalcStmt->execute();
                    $recalcStmt->close();

                    $conn->commit();
                    $message = "Successfully assigned {$assignedCount} student(s) to section {$section['section_code']}!";
                    $messageType = "success";
                } catch (Exception $e) {
                    $conn->rollback();
                    $message = "Error assigning students: " . $e->getMessage();
                    $messageType = "error";
                }
            }
        }
    }
}

// Helper function
function assignStudentToSection($conn, $userId, $sectionCode) {
    $updateUserQuery = "UPDATE users SET course_section = ? WHERE id = ?";
    $stmt = $conn->prepare($updateUserQuery);
    $stmt->bind_param("si", $sectionCode, $userId);
    if (!$stmt->execute()) throw new Exception("Execute failed (users): " . $stmt->error);
    $stmt->close();

    $updateStatusQuery = "UPDATE student_academic_status SET course_section = ? WHERE student_id = ?";
    $stmt2 = $conn->prepare($updateStatusQuery);
    $stmt2->bind_param("si", $sectionCode, $userId);
    if (!$stmt2->execute()) throw new Exception("Execute failed (status): " . $stmt2->error);
    $stmt2->close();

    $updateAppQuery = "UPDATE student_applications SET assigned_section = ?, section_assigned_at = NOW() WHERE student_number = (SELECT student_number FROM users WHERE id = ? LIMIT 1)";
    $stmt3 = $conn->prepare($updateAppQuery);
    $stmt3->bind_param("si", $sectionCode, $userId);
    if (!$stmt3->execute()) throw new Exception("Execute failed (apps): " . $stmt3->error);
    $stmt3->close();
}

// --- DATA FETCHING ---
$filterCollege = isset($_GET['college']) ? (int)$_GET['college'] : 0;
$filterCourse = isset($_GET['course']) ? (int)$_GET['course'] : 0;
$filterYearLevel = isset($_GET['year_level']) ? (int)$_GET['year_level'] : 0;

$where = "WHERE cs.school_year_id = " . $activeYear['id'];
if ($filterCollege > 0) $where .= " AND cs.college_id = $filterCollege";
if ($filterCourse > 0) $where .= " AND cs.course_id = $filterCourse";
if ($filterYearLevel > 0) $where .= " AND cs.year_level = $filterYearLevel";

$sectionsQuery = "SELECT cs.*, c.course_code, c.course_name, col.college_code, col.college_name 
                  FROM course_sections cs 
                  INNER JOIN courses c ON cs.course_id = c.id 
                  INNER JOIN colleges col ON cs.college_id = col.id 
                  $where 
                  ORDER BY col.college_code, c.course_code, cs.year_level, cs.section_code";
$sectionsResult = $db->query($sectionsQuery);

$colleges = $db->query("SELECT id, college_code, college_name FROM colleges WHERE is_active = 1 ORDER BY college_name");
$coursesQuery = "SELECT c.id, c.course_code, c.course_name, c.college_id FROM courses c WHERE c.is_active = 1 ORDER BY c.course_name";
$coursesResult = $db->query($coursesQuery);
$allCourses = [];
while ($row = $coursesResult->fetch_assoc()) $allCourses[] = $row;

$activeYearId = $activeYear['id'];
$statsQuery = "SELECT 
    COUNT(*) AS total_sections, 
    SUM(CASE WHEN cs.is_active = 0 THEN 1 ELSE 0 END) AS inactive_sections, 
    (SELECT COUNT(*) FROM users u WHERE u.role = 'student' AND u.is_active = 1 AND (u.course_section IS NULL OR u.course_section = '')) AS total_unassigned, 
    (SELECT SUM(current_enrolled) FROM course_sections WHERE school_year_id = ?) AS total_students_assigned, 
    SUM(CASE WHEN current_enrolled >= max_students THEN 1 ELSE 0 END) AS full_sections 
    FROM course_sections cs WHERE cs.school_year_id = ?";
$statsStmt = $conn->prepare($statsQuery);
$statsStmt->bind_param("ii", $activeYearId, $activeYearId);
$statsStmt->execute();
$stats = $statsStmt->get_result()->fetch_assoc();
$statsStmt->close();

$unassignedStudentsQuery = "SELECT u.id, u.student_number, u.first_name, u.last_name, u.year_level as current_year_level, c.course_code, co.college_code 
                            FROM users u 
                            LEFT JOIN courses c ON u.course_id = c.id 
                            LEFT JOIN colleges co ON u.college_id = co.id 
                            WHERE u.role = 'student' AND u.is_active = 1 
                            AND (u.course_section IS NULL OR u.course_section = '' OR u.course_section = 'NULL') 
                            ORDER BY u.last_name, u.first_name";
$unassignedStudentsResult = $db->query($unassignedStudentsQuery);
$unassignedStudents = [];
if ($unassignedStudentsResult) {
    while ($row = $unassignedStudentsResult->fetch_assoc()) {
        $unassignedStudents[] = $row;
    }
}
$totalUnassigned = count($unassignedStudents);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Section Management - <?php echo defined('SITE_NAME') ? SITE_NAME : 'Registrar Portal'; ?></title>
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
            width: 250px;
            position: absolute;
            left: -250px;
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

        .sidebar-container:hover { width: 250px; }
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

        .sidebar-container:hover ~ .body-overlay {
            opacity: 1;
            pointer-events: auto;
        }

        .side-link {
            display: flex;
            align-items: center;
            padding: 12px 25px;
            color: #ecf0f1;
            text-decoration: none;
            font-size: 14px;
            transition: background 0.2s;
            border-left: 3px solid transparent;
            position: relative;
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

        .welcome-section {
            text-align: center;
            margin-bottom: 50px;
        }
        .welcome-title {
            font-size: 24px;
            font-weight: 300;
            color: var(--text-dark);
            margin-bottom: 8px;
        }
        .welcome-meta {
            font-size: 13px;
            color: var(--text-light);
            display: inline-block;
            background: white;
            padding: 5px 15px;
            border-radius: 20px;
            border: 1px solid var(--border);
        }
        .welcome-meta strong { color: var(--primary); }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 25px;
            margin-bottom: 50px;
        }
        .stat-card {
            background: var(--white);
            padding: 25px;
            border-radius: 8px;
            border: 1px solid var(--border);
            text-align: center;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(0,0,0,0.03);
            border-color: var(--primary);
        }
        .stat-value {
            font-size: 32px;
            font-weight: 700;
            color: var(--text-dark);
            margin-bottom: 5px;
            line-height: 1;
        }
        .stat-label {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
        }

        /* Alert */
        .alert {
            padding: 15px 20px;
            border-radius: 8px;
            margin-bottom: 25px;
            border-left: 4px solid;
            font-size: 14px;
        }
        .alert-success {
            background: #d4edda;
            border-left-color: #27ae60;
            color: #155724;
        }
        .alert-error {
            background: #f8d7da;
            border-left-color: #e74c3c;
            color: #721c24;
        }

        /* Card */
        .card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 30px;
            overflow: hidden;
        }
        .card-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .card-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }

        /* Filter Bar */
        .filter-bar {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: flex-end;
        }
        .filter-bar select {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 13px;
            min-width: 140px;
        }

        /* Table */
        .table-container { overflow-x: auto; }
        .table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .table th {
            text-align: left;
            padding: 15px 25px;
            color: var(--text-light);
            font-weight: 600;
            border-bottom: 1px solid var(--border);
            background: #fafafa;
        }
        .table td {
            padding: 15px 25px;
            border-bottom: 1px solid var(--border);
        }
        .table tr:last-child td { border-bottom: none; }
        .table tbody tr:hover { background: #f8f9ff; }

        /* Progress Bar */
        .progress-bar {
            width: 100%;
            height: 20px;
            background: #edf2f7;
            border-radius: 10px;
            overflow: hidden;
        }
        .progress-fill {
            height: 100%;
            background: linear-gradient(90deg, var(--primary) 0%, var(--primary-dark) 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 11px;
            color: white;
            font-weight: 600;
            transition: width 0.3s ease;
        }
        .progress-fill.warning {
            background: linear-gradient(90deg, #f39c12 0%, #e67e22 100%);
        }
        .progress-fill.danger {
            background: linear-gradient(90deg, #e74c3c 0%, #c0392b 100%);
        }

        /* Badges */
        .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-active {
            background: #d4edda;
            color: #155724;
        }
        .badge-inactive {
            background: #fed7d7;
            color: #742a2a;
        }

        /* Buttons */
        .btn {
            padding: 8px 16px;
            border-radius: 5px;
            border: none;
            font-size: 13px;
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
        .btn-danger {
            background: #e74c3c;
            color: white;
        }
        .btn-info {
            background: #3498db;
            color: white;
        }
        .btn-sm {
            padding: 6px 12px;
            font-size: 12px;
        }
        .btn-outline {
            background: transparent;
            border: 1px solid var(--border);
            color: var(--text-dark);
        }
        .btn-outline:hover {
            background: #f8f9ff;
        }

        /* Modal */
        .modal {
            display: none;
            position: fixed;
            z-index: 3000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            backdrop-filter: blur(2px);
            overflow-y: auto;
        }
        .modal-content {
            background: white;
            margin: 3% auto;
            padding: 0;
            width: 90%;
            max-width: 800px;
            border-radius: 8px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
            animation: slideDown 0.3s ease-out;
        }
        @keyframes slideDown {
            from { transform: translateY(-20px); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }
        .modal-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #fafafa;
        }
        .modal-title {
            font-size: 16px;
            font-weight: 600;
            color: var(--text-dark);
        }
        .close-btn {
            font-size: 24px;
            color: var(--text-light);
            cursor: pointer;
            border: none;
            background: none;
        }
        .close-btn:hover {
            color: var(--text-dark);
        }
        .modal-body {
            padding: 25px;
            max-height: 60vh;
            overflow-y: auto;
        }
        .modal-footer {
            padding: 20px 25px;
            border-top: 1px solid var(--border);
            text-align: right;
            background: #fafafa;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }

        /* Form Elements */
        .form-group {
            margin-bottom: 20px;
        }
        .form-group label {
            display: block;
            margin-bottom: 8px;
            color: var(--text-dark);
            font-weight: 600;
            font-size: 13px;
        }
        .form-input, .form-select {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 5px;
            font-size: 14px;
            transition: border 0.2s;
        }
        .form-input:focus, .form-select:focus {
            border-color: var(--primary);
            outline: none;
        }
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }
        .info-box {
            background: #ebf8ff;
            border: 1px solid #bee3f8;
            color: #2c5282;
            padding: 15px;
            border-radius: 8px;
            font-size: 13px;
            line-height: 1.6;
            margin-bottom: 20px;
        }

        /* Tabs */
        .tabs {
            display: flex;
            gap: 5px;
            border-bottom: 2px solid var(--border);
            margin-bottom: 20px;
        }
        .tab {
            padding: 12px 20px;
            cursor: pointer;
            border: none;
            background: none;
            font-weight: 600;
            color: var(--text-light);
            font-size: 14px;
            border-bottom: 2px solid transparent;
            margin-bottom: -2px;
            transition: all 0.2s;
        }
        .tab:hover {
            color: var(--primary);
        }
        .tab.active {
            color: var(--primary);
            border-bottom-color: var(--primary);
        }
        .tab-content {
            display: none;
        }
        .tab-content.active {
            display: block;
        }

        /* Student Lists */
        .list-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            padding: 10px 15px;
            background: #f8f9ff;
            border-radius: 5px;
        }
        .students-list-container {
            max-height: 350px;
            overflow-y: auto;
            border: 1px solid var(--border);
            border-radius: 5px;
        }
        .students-list-container table {
            font-size: 13px;
        }
        .students-list-container thead {
            position: sticky;
            top: 0;
            z-index: 10;
        }

        .transfer-controls {
            background: #ebf8ff;
            padding: 15px;
            border-radius: 8px;
            margin-top: 15px;
            border: 1px solid #bee3f8;
            display: none;
        }
        .transfer-controls.active {
            display: block;
        }

        #existing_sections_info {
            font-size: 13px;
            padding: 10px;
            background: #f7fafc;
            border-radius: 6px;
            border: 1px dashed #cbd5e0;
            margin-top: 5px;
            min-height: 40px;
        }

        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: #999;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
            .filter-bar {
                flex-direction: column;
                align-items: stretch;
            }
            .filter-bar select {
                width: 100%;
            }
            .form-row {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Registrar Portal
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
            
            <a href="dashboard.php" class="side-link">
                <span class="side-icon">🏠</span> Dashboard
            </a>
            <a href="review_applications.php" class="side-link">
                <span class="side-icon">📋</span> Review Applications
            </a>
            <a href="exam_management.php" class="side-link">
                <span class="side-icon">📝</span> Exam Management
            </a>
            <a href="migrate_students.php" class="side-link">
                <span class="side-icon">🎓</span> Migrate Students
            </a>
            <a href="batch_promotion.php" class="side-link">
                <span class="side-icon">📈</span> Batch Promotion
            </a>
            <a href="section_management.php" class="side-link">
                <span class="side-icon">📚</span> Section Management
            </a>
            <a href="student_records.php" class="side-link">
                <span class="side-icon">📋</span> Student Records
            </a>
            <a href="generate_cor.php" class="side-link">
                <span class="side-icon">🖨️</span> Generate COR
            </a>
            <a href="reports.php" class="side-link">
                <span class="side-icon">📊</span> Reports
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="welcome-section">
            <h1 class="welcome-title">Section Management</h1>
            <div class="welcome-meta">
                <strong><?php echo htmlspecialchars($activeYear['year_name']); ?></strong>
                <?php if ($activeYear['semester']): ?>
                    &nbsp;&bull;&nbsp; <?php echo htmlspecialchars($activeYear['semester']); ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?>">
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-value" style="color: #3498db;"><?php echo number_format($stats['total_sections'] ?? 0); ?></div>
                <div class="stat-label">Total Sections</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #27ae60;"><?php echo number_format($stats['total_students_assigned'] ?? 0); ?></div>
                <div class="stat-label">Assigned Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #f39c12;"><?php echo number_format($stats['total_unassigned'] ?? 0); ?></div>
                <div class="stat-label">Unassigned Students</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="color: #e74c3c;"><?php echo number_format($stats['full_sections'] ?? 0); ?></div>
                <div class="stat-label">Full Sections</div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <div class="card-title">Course Sections</div>
                <button onclick="openCreateModal()" class="btn btn-primary">+ Create Section</button>
            </div>

            <form method="GET" action="" class="filter-bar">
                <select name="college" onchange="this.form.submit()">
                    <option value="0">All Colleges</option>
                    <?php $colleges->data_seek(0); while ($college = $colleges->fetch_assoc()): ?>
                        <option value="<?php echo $college['id']; ?>" <?php echo ($filterCollege == $college['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($college['college_code']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
                <select name="course" onchange="this.form.submit()">
                    <option value="0">All Courses</option>
                    <?php foreach ($allCourses as $course): ?>
                        <?php if ($filterCollege > 0 && $course['college_id'] != $filterCollege) continue; ?>
                        <option value="<?php echo $course['id']; ?>" <?php echo ($filterCourse == $course['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($course['course_code']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <select name="year_level" onchange="this.form.submit()">
                    <option value="0">All Year Levels</option>
                    <?php for($yl=1; $yl<=5; $yl++): ?>
                        <option value="<?php echo $yl; ?>" <?php echo ($filterYearLevel == $yl) ? 'selected' : ''; ?>>Year <?php echo $yl; ?></option>
                    <?php endfor; ?>
                </select>
                <?php if ($filterCollege > 0 || $filterCourse > 0 || $filterYearLevel > 0): ?>
                    <a href="section_management.php" class="btn btn-outline">Clear Filters</a>
                <?php endif; ?>
            </form>

            <div class="table-container">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Section Code</th>
                            <th>College & Course</th>
                            <th>Year Level</th>
                            <th style="width: 220px;">Capacity</th>
                            <th>Status</th>
                            <th style="text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($sectionsResult && $sectionsResult->num_rows > 0): ?>
                            <?php while ($section = $sectionsResult->fetch_assoc()): ?>
                                <?php
                                    $percentage = ($section['max_students'] > 0) ? ($section['current_enrolled'] / $section['max_students']) * 100 : 0;
                                    $progressClass = ($percentage >= 100) ? 'danger' : (($percentage >= 85) ? 'warning' : '');
                                ?>
                                <tr>
                                    <td>
                                        <strong style="color: var(--primary); font-size: 14px;"><?php echo htmlspecialchars($section['section_code']); ?></strong><br>
                                        <small style="color: var(--text-light);"><?php echo htmlspecialchars($section['section_name']); ?></small>
                                    </td>
                                    <td>
                                        <div style="font-weight: 500;"><?php echo htmlspecialchars($section['course_code']); ?></div>
                                        <small style="color: var(--text-light);"><?php echo htmlspecialchars($section['college_code']); ?></small>
                                    </td>
                                    <td>Year <?php echo $section['year_level']; ?></td>
                                    <td>
                                        <div style="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: 12px;">
                                            <span><strong><?php echo $section['current_enrolled']; ?></strong> enrolled</span>
                                            <span><?php echo $section['max_students']; ?> max</span>
                                        </div>
                                        <div class="progress-bar">
                                            <div class="progress-fill <?php echo $progressClass; ?>" style="width: <?php echo min(100, $percentage); ?>%"></div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?php echo $section['is_active'] ? 'active' : 'inactive'; ?>">
                                            <?php echo $section['is_active'] ? 'Active' : 'Inactive'; ?>
                                        </span>
                                    </td>
                                    <td style="text-align: right;">
                                        <button onclick='openAssignModal(<?php echo json_encode($section); ?>)' class="btn btn-info btn-sm" title="Manage Students">
                                            👥 Students
                                        </button>
                                        <button onclick='openEditModal(<?php echo json_encode($section); ?>)' class="btn btn-outline btn-sm" title="Edit">
                                            ✏️
                                        </button>
                                        <button onclick="confirmDelete(<?php echo $section['id']; ?>)" class="btn btn-outline btn-sm" style="color: #e74c3c; border-color: #e74c3c;" title="Delete">
                                            🗑️
                                        </button>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="empty-state">
                                    No sections found. Try adjusting filters or create a new section.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div id="createModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Create New Section</div>
                <button class="close-btn" onclick="closeCreateModal()">&times;</button>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="create_section" value="1">
                
                <div class="modal-body">
                    <div class="info-box">
                        <strong>💡 Instructions:</strong> Select the Year of Entry to determine the Year Level. Sections are auto-numbered based on existing records.
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>College <span style="color: #e74c3c;">*</span></label>
                            <select name="college_id" id="create_college_id" class="form-select" required onchange="filterCoursesByCollege('create_college_id', 'create_course_id'); checkExistingSections();">
                                <option value="">Select College</option>
                                <?php $colleges->data_seek(0); while ($college = $colleges->fetch_assoc()): ?>
                                    <option value="<?php echo $college['id']; ?>">
                                        <?php echo htmlspecialchars($college['college_code']); ?>
                                    </option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Course <span style="color: #e74c3c;">*</span></label>
                            <select name="course_id" id="create_course_id" class="form-select" required onchange="checkExistingSections()">
                                <option value="">Select College First</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Target Year Level (via Entry Year) <span style="color: #e74c3c;">*</span></label>
                        <select name="entry_year" id="create_entry_year" class="form-select" required onchange="checkExistingSections()">
                            <option value="">Select Year of Entry</option>
                            <?php
                                $currentYear = date('Y');
                                for ($i = 0; $i < 6; $i++) { 
                                    $year = $currentYear - $i;
                                    $level = $i + 1;
                                    echo "<option value='{$year}'>{$year} (Year Level {$level})</option>";
                                }
                            ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>System Check:</label>
                        <div id="existing_sections_info" style="color: var(--text-light); font-style: italic;">
                            Select options above to see next available section number.
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" onclick="closeCreateModal()" class="btn btn-outline">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Section</button>
                </div>
            </form>
        </div>
    </div>

    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div class="modal-title">Edit Section</div>
                <button class="close-btn" onclick="closeEditModal()">&times;</button>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="section_id" id="edit_section_id">
                <input type="hidden" name="update_section" value="1">
                
                <div class="modal-body">
                    <div class="form-group">
                        <label>Section Code (Read-only)</label>
                        <input type="text" id="edit_section_code" class="form-input" readonly style="background: #f8f9ff;">
                    </div>
                    <div class="form-group">
                        <label>Section Name</label>
                        <input type="text" name="section_name" id="edit_section_name" class="form-input" required>
                    </div>
                    <div class="form-group">
                        <label>Maximum Capacity</label>
                        <input type="number" name="max_students" id="edit_max_students" class="form-input" required min="1" max="100">
                    </div>
                    <div class="form-group" style="display: flex; align-items: center; gap: 10px;">
                        <input type="checkbox" name="is_active" id="edit_is_active" style="width: auto;">
                        <label for="edit_is_active" style="margin: 0; cursor: pointer;">Active Section</label>
                    </div>
                </div>
                
                <div class="modal-footer">
                    <button type="button" onclick="closeEditModal()" class="btn btn-outline">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <div id="assignModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <div id="assign_title" class="modal-title">Manage Students</div>
                    <small id="assign_subtitle" style="color: var(--text-light);">Section Details</small>
                </div>
                <button class="close-btn" onclick="closeAssignModal()">&times;</button>
            </div>
            
            <div class="modal-body">
                <div class="tabs">
                    <button type="button" id="tab_btn_unassigned" class="tab active" onclick="switchTab('unassigned', this)">➕ Add Students</button>
                    <button type="button" id="tab_btn_assigned" class="tab" onclick="switchTab('assigned', this)">📋 Current Class List</button>
                </div>

                <div id="unassigned_tab" class="tab-content active">
                    <form method="POST" id="assignForm">
                        <input type="hidden" name="section_id" id="assign_section_id">
                        <input type="hidden" name="assign_students_manual" value="1">
                        
                        <div class="list-toolbar">
                            <div style="font-size: 13px;">
                                <strong>Slots Available:</strong> <span id="available_slots_assign" style="color: #27ae60;">0</span>
                            </div>
                            <div style="font-size: 13px;">
                                <strong>Selected:</strong> <span id="selected_students_count_assign">0</span>
                            </div>
                        </div>
                        
                        <div id="unassigned_list" class="students-list-container">
                            <div style="padding: 20px; text-align: center; color: var(--text-light);">Loading...</div>
                        </div>
                        
                        <div style="text-align: right; margin-top: 15px;">
                            <button type="submit" class="btn btn-primary">✅ Assign Selected</button>
                        </div>
                    </form>
                </div>

                <div id="assigned_tab" class="tab-content">
                    <form method="POST" id="manageExistingForm">
                        <div class="list-toolbar">
                            <div style="display: flex; gap: 10px;">
                                <button type="button" class="btn btn-sm btn-outline" id="mode_unassign" onclick="setManageMode('unassign')">🗑️ Remove</button>
                                <button type="button" class="btn btn-sm btn-outline" id="mode_transfer" onclick="setManageMode('transfer')">➡️ Transfer</button>
                            </div>
                            <div style="font-size: 13px;">
                                <strong>Selected:</strong> <span id="selected_students_count_manage">0</span>
                            </div>
                        </div>

                        <div id="assigned_list" class="students-list-container">
                            <div style="padding: 20px; text-align: center; color: var(--text-light);">Loading...</div>
                        </div>

                        <div id="action_area_unassign" class="transfer-controls active">
                            <p style="margin-bottom: 10px; font-size: 14px; color: #e74c3c;"><strong>Remove from Section</strong></p>
                            <p style="font-size: 13px; color: var(--text-light); margin-bottom: 10px;">Selected students will become unassigned.</p>
                            <input type="hidden" name="unassign_students" value="1">
                            <button type="submit" class="btn btn-danger btn-sm" onclick="return confirm('Remove selected students?')">Confirm Removal</button>
                        </div>

                        <div id="action_area_transfer" class="transfer-controls">
                            <p style="margin-bottom: 10px; font-size: 14px; color: var(--primary);"><strong>Transfer to Another Section</strong></p>
                            <div class="form-group" style="margin-bottom: 10px;">
                                <label style="font-size: 13px;">Target Section:</label>
                                <select name="target_section_id" id="transfer_target_select" class="form-select" style="font-size: 13px;">
                                    <option value="">Loading...</option>
                                </select>
                            </div>
                            <button type="submit" name="transfer_students" value="1" class="btn btn-primary btn-sm" onclick="return validateTransfer()">Confirm Transfer</button>
                        </div>
                    </form>
                </div>
            </div>
            
            <div class="modal-footer">
                <button type="button" onclick="closeAssignModal()" class="btn btn-outline">Close</button>
            </div>
        </div>
    </div>

    <form method="POST" id="deleteForm" style="display: none;">
        <input type="hidden" name="section_id" id="delete_section_id">
        <input type="hidden" name="delete_section" value="1">
    </form>

    <script>
        const allCourses = <?php echo json_encode($allCourses); ?>;
        const currentSystemYear = <?php echo date('Y'); ?>;

        function filterCoursesByCollege(collegeSelectId, courseSelectId) {
            const collegeId = document.getElementById(collegeSelectId).value;
            const courseSelect = document.getElementById(courseSelectId);
            courseSelect.innerHTML = '<option value="">Select Course</option>'; // Clear options

            if (collegeId) {
                allCourses.filter(c => c.college_id == collegeId).forEach(course => {
                    const option = new Option(`${course.course_code} - ${course.course_name}`, course.id);
                    courseSelect.add(option);
                });
            }
        }

        function checkExistingSections() {
            const entryYearSelect = document.getElementById('create_entry_year');
            const collegeId = document.getElementById('create_college_id').value;
            const courseId = document.getElementById('create_course_id').value;
            const schoolYearId = <?php echo $activeYear['id']; ?>;
            const infoDiv = document.getElementById('existing_sections_info');

            let yearLevel = 0;
            if (entryYearSelect.value) {
                yearLevel = (currentSystemYear - parseInt(entryYearSelect.value)) + 1;
            }

            if (yearLevel > 0 && collegeId && courseId) {
                infoDiv.innerHTML = '<span style="color: var(--primary);">Checking database...</span>';
                fetch(`get_existing_sections.php?college_id=${collegeId}&course_id=${courseId}&year_level=${yearLevel}&school_year_id=${schoolYearId}`)
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            if (data.sections.length > 0) {
                                infoDiv.innerHTML = `<strong>Existing:</strong> ${data.sections.join(', ')}. <span style='color:#27ae60'>Next: -${data.sections.length + 1}</span>`;
                            } else {
                                infoDiv.innerHTML = `<span style='color: #27ae60;'>No sections yet. This will be Section -1.</span>`;
                            }
                        } else {
                            infoDiv.innerHTML = `<span style='color: #e74c3c;'>Error fetching info.</span>`;
                        }
                    })
                    .catch(err => {
                         infoDiv.innerHTML = `<span style='color: #e74c3c;'>Error connecting to server.</span>`;
                    });
            } else {
                infoDiv.innerHTML = '<span style="color: var(--text-light); font-style: italic;">Complete the selection to see details.</span>';
            }
        }

        // Modal Functions
        function openCreateModal() {
            document.getElementById('createModal').style.display = 'block';
        }
        function closeCreateModal() {
            document.getElementById('createModal').style.display = 'none';
        }
        
        function openEditModal(section) {
            document.getElementById('edit_section_id').value = section.id;
            document.getElementById('edit_section_code').value = section.section_code;
            document.getElementById('edit_section_name').value = section.section_name;
            document.getElementById('edit_max_students').value = section.max_students;
            document.getElementById('edit_is_active').checked = section.is_active == 1;
            document.getElementById('editModal').style.display = 'block';
        }
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }

        function openAssignModal(section) {
            document.getElementById('assign_title').textContent = `Manage: ${section.section_code}`;
            document.getElementById('assign_subtitle').textContent = `${section.course_code} • Year ${section.year_level} • Capacity: ${section.max_students}`;
            document.getElementById('assign_section_id').value = section.id;

            const availableSlots = Math.max(0, section.max_students - section.current_enrolled);
            document.getElementById('available_slots_assign').textContent = availableSlots;

            switchTab('unassigned', document.getElementById('tab_btn_unassigned'));
            loadUnassignedStudents(section);
            loadAssignedStudents(section);
            loadTransferTargets(section);

            document.getElementById('assignModal').style.display = 'block';
        }
        function closeAssignModal() {
            document.getElementById('assignModal').style.display = 'none';
        }

        function switchTab(tabId, buttonElement) {
            document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
            if(buttonElement) buttonElement.classList.add('active');
            document.getElementById(tabId + '_tab').classList.add('active');
        }

        function loadUnassignedStudents(section) {
            const div = document.getElementById('unassigned_list');
            div.innerHTML = '<div style="padding: 20px; text-align: center;">Loading...</div>';
            
            fetch(`get_section_students.php?type=unassigned&course_id=${section.course_id}&year_level=${section.year_level}&college_id=${section.college_id}`)
                .then(r => r.json())
                .then(data => {
                    renderTable(div, data.students, 'selected_students', 'selected_students_count_assign');
                });
        }

        function loadAssignedStudents(section) {
            const div = document.getElementById('assigned_list');
            div.innerHTML = '<div style="padding: 20px; text-align: center;">Loading...</div>';
            
            fetch(`get_section_students.php?type=assigned&section_code=${encodeURIComponent(section.section_code)}`)
                .then(r => r.json())
                .then(data => {
                    renderTable(div, data.students, 'selected_students_transfer', 'selected_students_count_manage');
                    setManageMode('unassign');
                });
        }

        function loadTransferTargets(section) {
            const select = document.getElementById('transfer_target_select');
            select.innerHTML = '<option>Loading...</option>';
            
            fetch(`get_section_students.php?type=transfer_targets&current_section=${encodeURIComponent(section.section_code)}&course_id=${section.course_id}&year_level=${section.year_level}`)
            .then(r => r.json())
            .then(data => {
                select.innerHTML = '<option value="">-- Select Target Section --</option>';
                if(data.success && data.sections.length > 0) {
                    data.sections.forEach(s => {
                        const avail = s.max_students - s.current_enrolled;
                        const opt = new Option(`${s.section_code} (${avail} slots left)`, s.id);
                        if(avail <= 0) opt.disabled = true;
                        select.add(opt);
                    });
                } else {
                    const opt = new Option("No other sections available", "");
                    opt.disabled = true;
                    select.add(opt);
                }
            });
        }

        function renderTable(container, students, checkboxName, countId) {
            if (!students || students.length === 0) {
                container.innerHTML = `<div style="padding: 30px; text-align: center; color: var(--text-light); font-style: italic;">No students found in this category.</div>`;
                return;
            }
            let html = `<table style="font-size: 13px;">
                        <thead>
                            <tr>
                                <th style="width: 40px;"><input type="checkbox" onchange="toggleAll('${container.id}', this.checked, '${checkboxName}', '${countId}')"></th>
                                <th>Name</th>
                                <th>Student #</th>
                            </tr>
                        </thead>
                        <tbody>`;
            students.forEach(s => {
                html += `<tr>
                            <td><input type="checkbox" name="${checkboxName}[]" value="${s.id}" onchange="updateCount('${container.id}', '${checkboxName}', '${countId}')"></td>
                            <td>${s.last_name}, ${s.first_name}</td>
                            <td>${s.student_number}</td>
                        </tr>`;
            });
            html += `</tbody></table>`;
            container.innerHTML = html;
        }

        function setManageMode(mode) {
            const btnUnassign = document.getElementById('mode_unassign');
            const btnTransfer = document.getElementById('mode_transfer');
            const areaUnassign = document.getElementById('action_area_unassign');
            const areaTransfer = document.getElementById('action_area_transfer');

            btnUnassign.className = 'btn btn-sm btn-outline';
            btnTransfer.className = 'btn btn-sm btn-outline';
            areaUnassign.style.display = 'none';
            areaTransfer.style.display = 'none';

            if (mode === 'unassign') {
                btnUnassign.className = 'btn btn-sm btn-danger';
                areaUnassign.style.display = 'block';
            } else {
                btnTransfer.className = 'btn btn-sm btn-primary';
                areaTransfer.style.display = 'block';
            }
        }

        function validateTransfer() {
            const target = document.getElementById('transfer_target_select').value;
            const count = parseInt(document.getElementById('selected_students_count_manage').innerText);
            
            if (count === 0) {
                alert("Please select students to transfer.");
                return false;
            }
            if (!target) {
                alert("Please select a target section.");
                return false;
            }
            return confirm(`Transfer ${count} student(s) to the selected section?`);
        }

        function toggleAll(containerId, checked, name, countId) {
            const container = document.getElementById(containerId);
            const boxes = container.querySelectorAll(`input[name="${name}[]"]`);
            boxes.forEach(b => b.checked = checked);
            updateCount(containerId, name, countId);
        }

        function updateCount(containerId, name, countId) {
            const container = document.getElementById(containerId);
            const count = container.querySelectorAll(`input[name="${name}[]"]:checked`).length;
            document.getElementById(countId).textContent = count;
        }

        function confirmDelete(id) {
            if(confirm("Are you sure? This section will be deleted permanently.")) {
                document.getElementById('delete_section_id').value = id;
                document.getElementById('deleteForm').submit();
            }
        }
        
        window.onclick = function(e) {
            if (e.target.classList.contains('modal')) {
                e.target.style.display = 'none';
            }
        }
    </script>
</body>
</html>