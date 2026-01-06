<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean']);

$db = Database::getInstance();
$user = getCurrentUser();

// Get dean's college
$deanCollegeId = $user['college_id'] ?? 0;

if ($deanCollegeId <= 0 && $user['role'] === 'dean') {
    die("Error: Dean account is not assigned to a college. Please contact the system administrator.");
}

$sectionId = isset($_GET['course_section_id']) ? intval($_GET['course_section_id']) : 0;
$yearLevel = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$semester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;

if (!$sectionId || !$yearLevel || !$semester) {
    echo json_encode(['error' => 'Missing parameters']);
    exit();
}

// Get students in this section from dean's college
$studentsQuery = "SELECT 
    u.id, 
    u.student_number, 
    CONCAT(u.first_name, ' ', u.last_name) as full_name,
    u.course_section
FROM users u
INNER JOIN course_sections cs ON u.course_section = cs.section_code
WHERE cs.id = '$sectionId' 
AND u.id = '$deanCollegeId'
AND u.year_level = '$yearLevel'
AND u.semester = '$semester'
AND u.role = 'student'
AND u.is_active = 1
ORDER BY u.last_name, u.first_name";

$result = $db->query($studentsQuery);
$students = [];

while ($row = $result->fetch_assoc()) {
    $students[] = $row;
}

header('Content-Type: application/json');
echo json_encode(['students' => $students]);
?>