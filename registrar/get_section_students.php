<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

$db = Database::getInstance();
header('Content-Type: application/json');

$type = isset($_GET['type']) ? $_GET['type'] : '';
$response = ['success' => false, 'message' => '', 'students' => []];

if ($type === 'unassigned') {
    // Get unassigned students for a specific course and year level
    $courseId = isset($_GET['course_id']) ? (int)$_GET['course_id'] : 0;
    $yearLevel = isset($_GET['year_level']) ? (int)$_GET['year_level'] : 0;
    $collegeId = isset($_GET['college_id']) ? (int)$_GET['college_id'] : 0;
    
    if ($courseId > 0 && $yearLevel > 0) {
        $query = "SELECT u.id, u.student_number, u.first_name, u.last_name
                  FROM users u
                  WHERE u.role = 'student'
                  AND u.is_active = 1
                  AND u.course_id = ?
                  AND u.year_level = ?
                  AND u.college_id = ?
                  AND (u.course_section IS NULL OR u.course_section = '' OR u.course_section = 'NULL')
                  ORDER BY u.last_name, u.first_name";
        
        $stmt = $db->getConnection()->prepare($query);
        $stmt->bind_param("iii", $courseId, $yearLevel, $collegeId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $response['students'][] = $row;
        }
        
        $response['success'] = true;
        $response['message'] = count($response['students']) . ' unassigned student(s) found';
        $stmt->close();
    } else {
        $response['message'] = 'Invalid parameters';
    }
    
} elseif ($type === 'assigned') {
    // Get students assigned to a specific section
    $sectionCode = isset($_GET['section_code']) ? $_GET['section_code'] : '';
    
    if ($sectionCode) {
        $query = "SELECT u.id, u.student_number, u.first_name, u.last_name
                  FROM users u
                  WHERE u.role = 'student'
                  AND u.is_active = 1
                  AND u.course_section = ?
                  ORDER BY u.last_name, u.first_name";
        
        $stmt = $db->getConnection()->prepare($query);
        $stmt->bind_param("s", $sectionCode);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $response['students'][] = $row;
        }
        
        $response['success'] = true;
        $response['message'] = count($response['students']) . ' assigned student(s) found';
        $stmt->close();
    } else {
        $response['message'] = 'Invalid section code';
    }
    
} elseif ($type === 'transfer_targets') {
    // Get available sections for transfer (same course, different section)
    $currentSectionCode = isset($_GET['current_section']) ? $_GET['current_section'] : '';
    $courseId = isset($_GET['course_id']) ? (int)$_GET['course_id'] : 0;
    $yearLevel = isset($_GET['year_level']) ? (int)$_GET['year_level'] : 0;
    
    if ($courseId > 0 && $yearLevel > 0) {
        $query = "SELECT cs.id, cs.section_code, cs.max_students,
                         (SELECT COUNT(*) FROM users WHERE course_section = cs.section_code AND is_active = 1) as current_enrolled
                  FROM course_sections cs
                  WHERE cs.course_id = ?
                  AND cs.year_level = ?
                  AND cs.section_code != ?
                  AND cs.is_active = 1
                  ORDER BY cs.section_code";
        
        $stmt = $db->getConnection()->prepare($query);
        $stmt->bind_param("iis", $courseId, $yearLevel, $currentSectionCode);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $sections = [];
        while ($row = $result->fetch_assoc()) {
            $row['available_slots'] = $row['max_students'] - $row['current_enrolled'];
            $sections[] = $row;
        }
        
        $response['success'] = true;
        $response['sections'] = $sections;
        $response['message'] = count($sections) . ' section(s) available for transfer';
        $stmt->close();
    } else {
        $response['message'] = 'Invalid parameters';
    }
}

echo json_encode($response);
?>