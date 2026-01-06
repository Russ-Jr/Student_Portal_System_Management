<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

$db = Database::getInstance();
$user = getCurrentUser();

use Dompdf\Dompdf;
use Dompdf\Options;

// ✅ Try to load Dompdf
$autoloadPath = __DIR__ . '/../vendor/autoload.php';
if (!file_exists($autoloadPath)) {
    die("<h3 style='color:red;'>❌ Dompdf not found.</h3><p>Please run <code>composer require dompdf/dompdf</code> or upload the vendor folder.</p>");
}
require_once $autoloadPath;

// Safe HTML helper
function h($value) {
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

// Get student ID
$studentId = isset($_GET['student_id']) ? intval($_GET['student_id']) : 0;
if ($studentId <= 0) {
    die('Invalid student ID');
}

// Fetch active school year
$activeYear = $db->query("SELECT * FROM school_years WHERE is_active = 1 LIMIT 1")->fetch_assoc();

// Fetch student details
$studentQuery = "
    SELECT 
        u.*, 
        c.course_name, 
        c.course_code, 
        col.college_name, 
        col.college_code,
        d.department_name
    FROM users u
    LEFT JOIN colleges col ON u.college_id = col.id
    LEFT JOIN departments d ON u.department_id = d.id
    LEFT JOIN courses c ON u.college_id = c.college_id
    WHERE u.id = $studentId
";
$studentDetails = $db->query($studentQuery)->fetch_assoc();
if (!$studentDetails) {
    die('Student not found.');
}

// Fetch enrollment subjects
$enrollmentQuery = "
    SELECT 
        s.subject_code, s.subject_name, s.units, s.lecture_hours, s.lab_hours,
        cs.section_name, cs.schedule_day, cs.schedule_time_start, cs.schedule_time_end,
        CONCAT(t.first_name, ' ', t.last_name) AS teacher_name
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    INNER JOIN subjects s ON cs.subject_id = s.id
    LEFT JOIN users t ON cs.teacher_id = t.id
    WHERE e.student_id = $studentId AND e.status = 'enrolled' AND e.is_approved = 1
";
$result = $db->query($enrollmentQuery);

$enrollmentData = [];
$totalUnits = 0;
while ($row = $result->fetch_assoc()) {
    $enrollmentData[] = $row;
    $totalUnits += (int)$row['units'];
}

// ==================================
// ✅ Build HTML (your existing layout)
// ==================================
ob_start();
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Certificate of Registration</title>
<style>
body { font-family: Arial, sans-serif; font-size: 12px; color: #333; }
h1, h2, h3 { text-align: center; margin: 0; padding: 0; }
table { width: 100%; border-collapse: collapse; margin-top: 10px; }
th, td { border: 1px solid #ccc; padding: 5px; font-size: 11px; }
th { background: #f2f2f2; }
.cor-title { text-align: center; font-size: 18px; margin-top: 10px; font-weight: bold; }
.info-row { display: flex; margin-bottom: 5px; }
.info-label { width: 150px; font-weight: bold; }
.signature { text-align: center; margin-top: 30px; }
.notes { background: #fff3cd; border-left: 4px solid #ffc107; padding: 10px; margin-top: 20px; font-size: 11px; }
</style>
</head>
<body>

<h1><?php echo SITE_NAME; ?></h1>
<h3><?php echo h($studentDetails['college_name']); ?></h3>
<p style="text-align:center;">Certificate of Registration<br>
<?php echo h($activeYear['year_name'] ?? ''); ?> - <?php echo h($activeYear['semester'] ?? ''); ?></p>

<hr>

<h3>Student Information</h3>
<table>
<tr><td><b>Student Number:</b></td><td><?php echo h($studentDetails['student_number']); ?></td></tr>
<tr><td><b>Name:</b></td><td><?php echo strtoupper(h($studentDetails['first_name'] . ' ' . $studentDetails['last_name'])); ?></td></tr>
<tr><td><b>Course:</b></td><td><?php echo h($studentDetails['course_code'].' - '.$studentDetails['course_name']); ?></td></tr>
<tr><td><b>College:</b></td><td><?php echo h($studentDetails['college_name']); ?></td></tr>
<tr><td><b>Department:</b></td><td><?php echo h($studentDetails['department_name']); ?></td></tr>
<tr><td><b>Year/Semester:</b></td><td><?php echo 'Year '.h($studentDetails['year_level']).' - Semester '.h($studentDetails['semester']); ?></td></tr>
</table>

<h3>Enrolled Subjects</h3>
<table>
<thead>
<tr>
<th>Code</th><th>Title</th><th>Units</th><th>Lec</th><th>Lab</th><th>Section</th><th>Schedule</th><th>Instructor</th>
</tr>
</thead>
<tbody>
<?php foreach ($enrollmentData as $subject): ?>
<tr>
<td><?php echo h($subject['subject_code']); ?></td>
<td><?php echo h($subject['subject_name']); ?></td>
<td align="center"><?php echo h($subject['units']); ?></td>
<td align="center"><?php echo h($subject['lecture_hours']); ?></td>
<td align="center"><?php echo h($subject['lab_hours']); ?></td>
<td><?php echo h($subject['section_name']); ?></td>
<td><?php echo h($subject['schedule_day']); ?> <?php echo date('g:i A', strtotime($subject['schedule_time_start'])); ?> - <?php echo date('g:i A', strtotime($subject['schedule_time_end'])); ?></td>
<td><?php echo h($subject['teacher_name']); ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>

<p><b>Total Subjects:</b> <?php echo count($enrollmentData); ?> &nbsp;&nbsp; | &nbsp;&nbsp; <b>Total Units:</b> <?php echo $totalUnits; ?></p>
<p><b>Date Issued:</b> <?php echo date('F d, Y'); ?></p>

<div class="notes">
<strong>Important Notes:</strong>
<ul>
<li>This Certificate of Registration is valid only for the specified academic period.</li>
<li>Any changes in enrollment must be processed through the Registrar's Office.</li>
<li>Students must attend all scheduled classes as per this registration.</li>
<li>This document must be presented when required by university officials.</li>
</ul>
</div>

<div class="signature">
<table width="100%">
<tr>
<td align="center">
<strong><?php echo h($user['first_name'].' '.$user['last_name']); ?></strong><br>University Registrar
</td>
<td align="center">
_______________________<br>College Dean
</td>
<td align="center">
<strong><?php echo strtoupper(h($studentDetails['first_name'].' '.$studentDetails['last_name'])); ?></strong><br>Student
</td>
</tr>
</table>
</div>

</body>
</html>

<?php
$html = ob_get_clean();

// ✅ Initialize Dompdf
$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$options->set('isRemoteEnabled', true);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

// ✅ Stream to browser (view not download)
$filename = 'COR_' . preg_replace('/\s+/', '_', $studentDetails['first_name'] . '_' . $studentDetails['last_name']) . '.pdf';
$dompdf->stream($filename, ["Attachment" => false]);
exit;
?>
