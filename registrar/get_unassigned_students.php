<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

header('Content-Type: application/json');

$db = Database::getInstance();
$conn = $db->getConnection();

$courseId = isset($_GET['course_id']) ? (int)$_GET['course_id'] : 0;
$collegeId = isset($_GET['college_id']) ? (int)$_GET['college_id'] : 0;
$yearLevel = isset($_GET['year_level']) ? (int)$_GET['year_level'] : 0;

if ($courseId == 0 || $collegeId == 0 || $yearLevel == 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
    exit();
}

// ⚠️ MODIFIED: Added joins to get course_code, college_code, and selected u.year_level
$studentsQuery = "SELECT u.id, u.student_number, u.last_name, u.first_name, 
                  u.year_level, c.course_code, co.college_code, 
                  sa.enrollment_date
                  FROM users u
                  LEFT JOIN student_applications sa ON u.student_number = sa.student_number
                  LEFT JOIN courses c ON u.course_id = c.id
                  LEFT JOIN colleges co ON u.college_id = co.id
                  WHERE u.course_id = ? 
                  AND u.college_id = ? 
                  AND u.year_level = ?
                  AND u.role = 'student'
                  AND u.is_active = 1
                  AND (u.course_section IS NULL OR u.course_section = '' OR u.course_section = 'NULL')
                  ORDER BY u.last_name ASC, sa.enrollment_date ASC";

$stmt = $conn->prepare($studentsQuery);
$stmt->bind_param("iii", $courseId, $collegeId, $yearLevel);
$stmt->execute();
$result = $stmt->get_result();

$students = [];
while ($row = $result->fetch_assoc()) {
    $students[] = $row;
}
$stmt->close();

echo json_encode([
    'success' => true,
    'students' => $students,
    'count' => count($students)
]);
?>