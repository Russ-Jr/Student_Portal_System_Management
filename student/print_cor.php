<?php
require_once '../config.php';
startSecureSession();
requireRole(['student']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

// Get student complete information
$studentQuery = "SELECT u.*, c.course_name, c.course_code, c.id as course_id,
                 col.college_name, col.college_code,
                 u.course_section, u.year_level, u.semester
                 FROM users u
                 LEFT JOIN courses c ON u.course_id = c.id
                 LEFT JOIN colleges col ON u.college_id = col.id
                 WHERE u.id = ? AND u.role = 'student'";
$stmt = $conn->prepare($studentQuery);
$stmt->bind_param("i", $user['id']);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Check if student has complete information (course, year, section)
$hasCompleteInfo = !empty($student['course_id']) && 
                   !empty($student['year_level']) && 
                   !empty($student['course_section']);

// If incomplete info, show error
if (!$hasCompleteInfo) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>COR Not Available - <?php echo SITE_NAME; ?></title>
        <style>
            body { font-family: sans-serif; background: #f5f7fa; display: flex; justify-content: center; align-items: center; height: 100vh; margin: 0; }
            .card { background: white; padding: 40px; border-radius: 8px; text-align: center; box-shadow: 0 2px 10px rgba(0,0,0,0.05); max-width: 400px; }
            h1 { color: #e74c3c; font-size: 20px; margin-bottom: 10px; }
            p { color: #666; font-size: 14px; line-height: 1.5; }
            .btn { display: inline-block; margin-top: 20px; padding: 10px 20px; background: #2c3e50; color: white; text-decoration: none; border-radius: 4px; font-size: 13px; }
        </style>
    </head>
    <body>
        <div class="card">
            <div style="font-size: 40px; margin-bottom: 15px;">⚠️</div>
            <h1>Incomplete Profile</h1>
            <p>Your academic record is incomplete (Course/Section missing). Please contact the Registrar.</p>
            <a href="dashboard.php" class="btn">Back to Dashboard</a>
        </div>
    </body>
    </html>
    <?php
    exit();
}

// Get active school year
$activeYearQuery = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
$activeYearResult = $db->query($activeYearQuery);
$activeYear = $activeYearResult->fetch_assoc();

// Get student's academic status
$statusQuery = "SELECT * FROM student_academic_status 
                WHERE student_id = ? 
                AND school_year_id = ?";
$stmt = $conn->prepare($statusQuery);
$schoolYearId = $activeYear['id'] ?? 0;
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$studentStatus = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Check if student is enrolled
if (!$studentStatus || !$studentStatus['is_enrolled']) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>Not Enrolled - <?php echo SITE_NAME; ?></title>
        <style>
            body { font-family: sans-serif; background: #f5f7fa; display: flex; justify-content: center; align-items: center; height: 100vh; margin: 0; }
            .card { background: white; padding: 40px; border-radius: 8px; text-align: center; box-shadow: 0 2px 10px rgba(0,0,0,0.05); max-width: 400px; }
            .btn { display: inline-block; margin: 5px; padding: 10px 20px; background: #27ae60; color: white; text-decoration: none; border-radius: 4px; font-size: 13px; }
            .btn-sec { background: #2c3e50; }
        </style>
    </head>
    <body>
        <div class="card">
            <div style="font-size: 40px; margin-bottom: 15px;">📝</div>
            <h1 style="font-size: 20px; margin-bottom: 10px;">Not Enrolled</h1>
            <p style="color: #666; font-size: 14px; margin-bottom: 20px;">You are not officially enrolled for this term yet.</p>
            <a href="enroll.php" class="btn">Enroll Now</a>
            <a href="dashboard.php" class="btn btn-sec">Dashboard</a>
        </div>
    </body>
    </html>
    <?php
    exit();
}

// Get enrolled classes
$enrolledClasses = [];
$totalUnits = 0;

$classesQuery = "SELECT 
    s.subject_code,
    s.subject_name,
    s.units,
    s.subject_type,
    cs.section_name,
    cs.schedule_day,
    cs.schedule_time_start,
    cs.schedule_time_end,
    cs.room,
    CONCAT(t.first_name, ' ', t.last_name) as teacher_name,
    e.is_approved,
    e.enrollment_date
    FROM enrollments e
    INNER JOIN class_sections cs ON e.class_section_id = cs.id
    INNER JOIN subjects s ON cs.subject_id = s.id
    INNER JOIN users t ON cs.teacher_id = t.id
    WHERE e.student_id = ?
    AND cs.school_year_id = ?
    AND e.status = 'enrolled'
    ORDER BY s.subject_code";

$stmt = $conn->prepare($classesQuery);
$stmt->bind_param("ii", $user['id'], $schoolYearId);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $enrolledClasses[] = $row;
    $totalUnits += $row['units'];
}
$stmt->close();

function ordinal($number) {
    $ends = ['th','st','nd','rd','th','th','th','th','th','th'];
    if ((($number % 100) >= 11) && (($number % 100) <= 13)) {
        return $number . 'th';
    }
    return $number . $ends[$number % 10];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>COR - <?php echo SITE_NAME; ?></title>
    <style>
        /* Base Styles */
        * { box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', Arial, sans-serif; 
            background: #e9ecef; 
            margin: 0; 
            padding: 40px 0;
            color: #333;
        }

        /* Paper Document Styles */
        .paper { 
            background: white; 
            width: 816px; /* 8.5 inches at 96dpi */
            min-height: 1056px; /* 11 inches at 96dpi */
            margin: 0 auto; 
            padding: 50px; 
            box-shadow: 0 4px 15px rgba(0,0,0,0.1); 
            position: relative;
        }

        /* Action Bar (Screen Only) */
        .action-bar { 
            position: fixed; 
            top: 0; 
            left: 0; 
            right: 0; 
            background: #2c3e50; 
            padding: 10px 20px; 
            display: flex; 
            justify-content: center; 
            gap: 15px; 
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
            z-index: 1000;
        }
        .btn { 
            padding: 8px 20px; 
            border-radius: 4px; 
            text-decoration: none; 
            font-size: 14px; 
            font-weight: 500; 
            cursor: pointer;
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .btn-primary { background: #27ae60; color: white; }
        .btn-primary:hover { background: #219150; }
        .btn-light { background: rgba(255,255,255,0.1); color: white; }
        .btn-light:hover { background: rgba(255,255,255,0.2); }

        /* Document Header */
        .doc-header { text-align: center; margin-bottom: 40px; border-bottom: 2px solid #333; padding-bottom: 20px; }
        .school-name { font-size: 24px; font-weight: 700; margin-bottom: 5px; text-transform: uppercase; letter-spacing: 1px; }
        .doc-title { font-size: 18px; font-weight: 600; text-transform: uppercase; color: #555; margin-top: 15px; }
        .doc-meta { font-size: 12px; color: #777; margin-top: 5px; }

        /* Student Info Grid */
        .info-grid { 
            display: grid; 
            grid-template-columns: 1fr 1fr; 
            gap: 15px 40px; 
            margin-bottom: 30px; 
            font-size: 13px;
        }
        .info-item { display: flex; border-bottom: 1px dotted #ccc; padding-bottom: 2px; }
        .label { font-weight: 600; width: 120px; color: #555; }
        .value { flex: 1; font-weight: 500; color: #000; }

        /* Table */
        .table-wrapper { margin-bottom: 40px; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; }
        th { 
            text-align: left; 
            padding: 10px 5px; 
            border-bottom: 2px solid #333; 
            text-transform: uppercase; 
            color: #333;
        }
        td { 
            padding: 8px 5px; 
            border-bottom: 1px solid #eee; 
            vertical-align: top;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        
        .total-row td { 
            border-top: 2px solid #333; 
            border-bottom: none; 
            font-weight: 700; 
            padding-top: 15px; 
            font-size: 13px;
        }

        /* Footer */
        .doc-footer { margin-top: 60px; display: flex; justify-content: space-between; font-size: 12px; }
        .signature-box { text-align: center; width: 200px; }
        .line { border-top: 1px solid #000; margin-top: 40px; margin-bottom: 5px; }
        .notes { 
            margin-top: 40px; 
            padding: 15px; 
            background: #f8f9fa; 
            border: 1px solid #eee; 
            font-size: 11px; 
            color: #666; 
            line-height: 1.5;
        }

        /* Print Specifics */
        @media print {
            body { background: white; padding: 0; }
            .paper { box-shadow: none; width: 100%; margin: 0; padding: 0; }
            .action-bar { display: none; }
            @page { margin: 0.5in; }
        }
    </style>
</head>
<body>

    <div class="action-bar">
        <button onclick="window.print()" class="btn btn-primary">🖨️ Print Document</button>
        <a href="dashboard.php" class="btn btn-light">Dashboard</a>
        <a href="enrollment_status.php" class="btn btn-light">Back to Schedule</a>
    </div>

    <div class="paper">
        
        <div class="doc-header">
            <div class="school-name"><?php echo SITE_NAME; ?></div>
            <div class="doc-meta">Office of the Registrar</div>
            <div class="doc-title">Certificate of Registration</div>
            <div class="doc-meta">
                Academic Year: <?php echo htmlspecialchars($activeYear['year_name']); ?>, 
                <?php echo htmlspecialchars($activeYear['semester']); ?>
            </div>
        </div>

        <div class="info-grid">
            <div class="info-item">
                <span class="label">Student No:</span>
                <span class="value"><?php echo htmlspecialchars($student['student_number']); ?></span>
            </div>
            <div class="info-item">
                <span class="label">Date Printed:</span>
                <span class="value"><?php echo date('M d, Y'); ?></span>
            </div>
            <div class="info-item">
                <span class="label">Name:</span>
                <span class="value" style="text-transform: uppercase;"><?php echo htmlspecialchars($student['last_name'] . ', ' . $student['first_name']); ?></span>
            </div>
            <div class="info-item">
                <span class="label">Course:</span>
                <span class="value"><?php echo htmlspecialchars($student['course_code']); ?></span>
            </div>
            <div class="info-item">
                <span class="label">Year/Section:</span>
                <span class="value"><?php echo ordinal($student['year_level']); ?> / <?php echo htmlspecialchars($student['course_section']); ?></span>
            </div>
            <div class="info-item">
                <span class="label">Status:</span>
                <span class="value">Enrolled</span>
            </div>
        </div>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th width="15%">Code</th>
                        <th width="35%">Description</th>
                        <th width="15%">Section</th>
                        <th width="25%">Schedule / Room</th>
                        <th width="10%" class="text-center">Units</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($enrolledClasses) > 0): ?>
                        <?php foreach ($enrolledClasses as $class): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($class['subject_code']); ?></strong></td>
                            <td><?php echo htmlspecialchars($class['subject_name']); ?></td>
                            <td><?php echo htmlspecialchars($class['section_name']); ?></td>
                            <td>
                                <div><?php echo htmlspecialchars($class['schedule_day']); ?></div>
                                <div style="color: #555; font-size: 11px;">
                                    <?php echo date('g:i A', strtotime($class['schedule_time_start'])); ?>-<?php echo date('g:i A', strtotime($class['schedule_time_end'])); ?>
                                    (<?php echo htmlspecialchars($class['room']); ?>)
                                </div>
                            </td>
                            <td class="text-center"><?php echo $class['units']; ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="total-row">
                            <td colspan="4" class="text-right">TOTAL UNITS ENROLLED</td>
                            <td class="text-center"><?php echo $totalUnits; ?></td>
                        </tr>
                    <?php else: ?>
                        <tr><td colspan="5" class="text-center" style="padding: 30px;">No subjects enrolled.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="notes">
            <strong>IMPORTANT REMINDERS:</strong>
            <ul style="margin: 5px 0 0 20px; padding: 0;">
                <li>This document serves as proof of your enrollment for the specified term.</li>
                <li>Please verify that all subjects listed are correct. Any discrepancies must be reported to the Registrar within 3 days.</li>
                <li>Keep this document for your personal file and future reference.</li>
                <li>This is a system-generated document.</li>
            </ul>
        </div>

        <div class="doc-footer">
            <div class="signature-box">
                <div class="line"></div>
                Student's Signature
            </div>
            <div class="signature-box">
                <img src="../images/NDAS-short-logo.png" style="height: 30px; opacity: 0.5; margin-bottom: -10px;">
                <div class="line"></div>
                <strong>University Registrar</strong><br>
                <span style="font-size: 10px; color: #777;">(Digitally Verified)</span>
            </div>
        </div>

    </div>

</body>
</html>