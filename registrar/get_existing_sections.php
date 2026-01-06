<?php
require_once '../config.php';
startSecureSession();
// Allow Registrar and Admin roles
if (!hasRole(['registrar', 'admin'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

header('Content-Type: application/json');

$db = Database::getInstance();
$conn = $db->getConnection();

// Get parameters from GET request
$collegeId = isset($_GET['college_id']) ? (int)$_GET['college_id'] : 0;
$courseId = isset($_GET['course_id']) ? (int)$_GET['course_id'] : 0;
$yearLevel = isset($_GET['year_level']) ? (int)$_GET['year_level'] : 0; // Use year_level directly
$schoolYearId = isset($_GET['school_year_id']) ? (int)$_GET['school_year_id'] : 0;

// Validate input
if ($collegeId <= 0 || $courseId <= 0 || $yearLevel <= 0 || $schoolYearId <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid parameters provided.']);
    exit();
}

// Query existing sections
$query = "SELECT section_code
          FROM course_sections
          WHERE college_id = ?
          AND course_id = ?
          AND year_level = ?
          AND school_year_id = ?
          ORDER BY section_code ASC";

$stmt = $conn->prepare($query);
if (!$stmt) {
     echo json_encode(['success' => false, 'message' => 'Database prepare error: ' . $conn->error]);
     exit();
}

$stmt->bind_param("iiii", $collegeId, $courseId, $yearLevel, $schoolYearId);
$stmt->execute();
$result = $stmt->get_result();

$sections = [];
while ($row = $result->fetch_assoc()) {
    $sections[] = $row['section_code'];
}
$stmt->close();

echo json_encode(['success' => true, 'sections' => $sections]);
?>