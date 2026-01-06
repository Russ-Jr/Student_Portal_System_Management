<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

$db = Database::getInstance();
$conn = $db->getConnection();

header('Content-Type: application/json');

$studentId = isset($_GET['student_id']) ? intval($_GET['student_id']) : 0;
$courseId = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;

if ($studentId <= 0 || $courseId <= 0) {
    echo json_encode(['error' => 'Invalid parameters']);
    exit;
}

$response = [
    'current_subjects' => [],
    'full_curriculum' => []
];

// ========== GET CURRENT SUBJECTS (Year 1, Semester 1) ==========
$currentSubjectsQuery = "SELECT 
    s.subject_code,
    s.subject_name,
    s.units,
    s.lecture_hours,
    s.lab_hours
    FROM curriculum curr
    INNER JOIN subjects s ON curr.subject_id = s.id
    WHERE curr.course_id = $courseId
    AND curr.year_level = 1
    AND curr.semester = 1
    AND curr.is_active = 1
    ORDER BY s.subject_code ASC";

$currentResult = $db->query($currentSubjectsQuery);
while ($row = $currentResult->fetch_assoc()) {
    $response['current_subjects'][] = $row;
}

// ========== GET FULL CURRICULUM (All Years & Semesters) ==========
$fullCurriculumQuery = "SELECT 
    curr.year_level,
    curr.semester,
    s.subject_code,
    s.subject_name,
    s.units
    FROM curriculum curr
    INNER JOIN subjects s ON curr.subject_id = s.id
    WHERE curr.course_id = $courseId
    AND curr.is_active = 1
    ORDER BY curr.year_level ASC, curr.semester ASC, s.subject_code ASC";

$fullResult = $db->query($fullCurriculumQuery);

$curriculum = [];
while ($row = $fullResult->fetch_assoc()) {
    $year = $row['year_level'];
    $sem = $row['semester'];
    
    if (!isset($curriculum[$year])) {
        $curriculum[$year] = [];
    }
    if (!isset($curriculum[$year][$sem])) {
        $curriculum[$year][$sem] = [];
    }
    
    $curriculum[$year][$sem][] = [
        'subject_code' => $row['subject_code'],
        'subject_name' => $row['subject_name'],
        'units' => $row['units']
    ];
}

$response['full_curriculum'] = $curriculum;

echo json_encode($response);
?>