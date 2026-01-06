<?php
require_once '../config.php';

$db = Database::getInstance();
$conn = $db->getConnection();
$application = null;
$error = '';

// Get application number from GET or POST
$applicationNumber = isset($_GET['app_number']) ? sanitize($_GET['app_number']) : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $applicationNumber = sanitize($_POST['application_number']);
}

if (!empty($applicationNumber)) {
    // ========== SECURE QUERY WITH EXAM STATUS ==========
    $query = "SELECT sa.*, 
              c1.course_name as first_choice_name, c1.course_code as first_choice_code,
              c2.course_name as second_choice_name, c2.course_code as second_choice_code,
              c3.course_name as third_choice_name, c3.course_code as third_choice_code,
              col.college_name,
              selected_col.college_name as selected_college_name,
              selected_col.college_code as selected_college_code,
              assigned_c.course_name as assigned_course_name, assigned_c.course_code as assigned_course_code,
              CONCAT(reviewer.first_name, ' ', reviewer.last_name) as reviewer_name,
              CONCAT(grader.first_name, ' ', grader.last_name) as grader_name
              FROM student_applications sa
              LEFT JOIN courses c1 ON sa.first_choice_course_id = c1.id
              LEFT JOIN courses c2 ON sa.second_choice_course_id = c2.id
              LEFT JOIN courses c3 ON sa.third_choice_course_id = c3.id
              LEFT JOIN colleges col ON sa.first_choice_college_id = col.id
              LEFT JOIN colleges selected_col ON sa.selected_college_id = selected_col.id
              LEFT JOIN courses assigned_c ON sa.assigned_course_id = assigned_c.id
              LEFT JOIN users reviewer ON sa.reviewed_by = reviewer.id
              LEFT JOIN users grader ON sa.exam_graded_by = grader.id
              WHERE sa.application_number = ?";
    
    $stmt = $conn->prepare($query);
    $stmt->bind_param("s", $applicationNumber);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        $application = $result->fetch_assoc();
    } else {
        $error = "Application number <strong>" . htmlspecialchars($applicationNumber) . "</strong> not found. Please verify your number.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Track Application - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f4f7f6;
            min-height: 100vh;
            padding: 20px;
        }
        .container {
            max-width: 900px;
            margin: 0 auto;
            background: white;
            padding: 40px;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.05);
        }
        .header {
            color: #4a4a4a;
            font-size: 32px;
            margin-bottom: 20px;
            text-align: center;
        }
        .subheader {
            color: #6c757d;
            font-size: 18px;
            margin-bottom: 30px;
            text-align: center;
        }
        .search-box {
            display: flex;
            justify-content: center;
            gap: 10px;
            margin-bottom: 40px;
        }
        .search-box input {
            padding: 12px;
            width: 70%;
            max-width: 400px;
            border: 2px solid #ccc;
            border-radius: 8px;
            font-size: 16px;
        }
        .search-box input:focus {
            outline: none;
            border-color: #007bff;
        }
        .search-box button {
            padding: 12px 25px;
            background: #007bff;
            color: white;
            border: none;
            border-radius: 8px;
            cursor: pointer;
        }
        .search-box button:hover {
            background: #0056b3;
        }
        .alert {
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            text-align: center;
        }
        .alert-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        .application-details {
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 30px;
        }
        .details-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            padding-bottom: 10px;
            border-bottom: 1px solid #e0e0e0;
        }
        .details-header h3 {
            font-size: 22px;
            color: #333;
        }
        .status-badge {
            padding: 5px 15px;
            border-radius: 20px;
            font-weight: bold;
            text-transform: uppercase;
            font-size: 14px;
        }
        .status-pending { background: #fff3cd; color: #856404; }
        .status-under_review { background: #e2e3e5; color: #383d41; }
        .status-approved { background: #d4edda; color: #155724; }
        .status-declined { background: #f8d7da; color: #721c24; }
        .status-enrolled { background: #cce5ff; color: #004085; }
        
        .detail-row {
            display: flex;
            justify-content: space-between;
            padding: 8px 0;
            border-bottom: 1px dotted #f1f1f1;
        }
        .detail-row:last-child { border-bottom: none; }
        .detail-label {
            font-weight: 500;
            color: #555;
            flex-basis: 35%;
        }
        .detail-value {
            color: #333;
            flex-basis: 65%;
            text-align: right;
        }
        
        .app-number-highlight {
            background: #e9f7ef;
            border-left: 4px solid #28a745;
            padding: 15px;
            margin: 15px 0;
            border-radius: 5px;
        }
        .app-number-highlight .app-num {
            font-size: 24px;
            font-weight: bold;
            color: #155724;
        }
        .app-number-highlight .suffix {
            color: #dc3545;
            font-size: 26px;
        }
        
        .college-highlight {
            background: #e7f3ff;
            border-left: 4px solid #007bff;
            padding: 15px;
            margin: 15px 0;
            border-radius: 5px;
        }
        .college-highlight strong {
            color: #004085;
            display: block;
            margin-bottom: 5px;
        }
        
        .exam-info-box {
            background: #fff3cd;
            border-left: 4px solid #ffc107;
            padding: 15px;
            margin: 15px 0;
            border-radius: 5px;
        }
        .exam-info-box.passed {
            background: #d4edda;
            border-left-color: #28a745;
        }
        .exam-info-box.failed {
            background: #f8d7da;
            border-left-color: #dc3545;
        }
        .exam-info-box strong {
            display: block;
            margin-bottom: 8px;
        }
        .exam-info-box p {
            margin: 5px 0;
            font-size: 14px;
        }
        
        .remarks-box {
            padding: 15px;
            border-radius: 6px;
            margin-top: 15px;
            font-size: 15px;
        }
        .remarks-box.approved {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        .remarks-box.declined {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        
        .timeline-section {
            padding: 20px 0;
            border-top: 1px solid #e0e0e0;
        }
        .timeline-section h3 {
            text-align: center;
            margin-bottom: 25px;
            color: #007bff;
        }
        .timeline {
            position: relative;
            padding-left: 50px;
        }
        .timeline::before {
            content: '';
            position: absolute;
            top: 0;
            left: 20px;
            height: 100%;
            width: 2px;
            background: #e0e0e0;
        }
        .timeline-item {
            position: relative;
            margin-bottom: 30px;
        }
        .timeline-dot {
            position: absolute;
            top: 0;
            left: 14px;
            width: 15px;
            height: 15px;
            border-radius: 50%;
            background: #ccc;
            z-index: 1;
        }
        .timeline-dot.active {
            background: #007bff;
            border: 3px solid #cce5ff;
        }
        .timeline-dot.success {
            background: #28a745;
            border: 3px solid #d4edda;
        }
        .timeline-dot.declined {
            background: #e74c3c;
            border: 3px solid #f8d7da;
        }
        .timeline-content {
            background: #f9f9f9;
            padding: 15px;
            border-radius: 8px;
            border: 1px solid #eee;
            margin-left: 30px;
        }
        .timeline-title {
            font-weight: bold;
            color: #333;
            margin-bottom: 5px;
        }
        .timeline-date {
            font-size: 13px;
            color: #777;
        }
        .back-link {
            text-align: center;
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #f1f1f1;
        }
        .back-link a {
            color: #007bff;
            text-decoration: none;
            font-weight: 500;
        }
        .back-link a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <div class="container">
        <h2 class="header">🔎 Application Status Tracker</h2>
        <p class="subheader">Enter your Application Number to check your submission progress.</p>

        <form method="POST" action="track.php">
            <div class="search-box">
                <input type="text" name="application_number" placeholder="Enter Application Number (e.g., 2025-00001A)" 
                       required value="<?php echo htmlspecialchars($applicationNumber); ?>">
                <button type="submit">Track</button>
            </div>
        </form>

        <?php if ($error): ?>
            <div class="alert alert-error"><?php echo $error; ?></div>
        <?php endif; ?>

        <?php if ($application): ?>
            <div class="application-details">
                <div class="details-header">
                    <h3>Application Details</h3>
                    <span class="status-badge status-<?php echo strtolower(str_replace(' ', '_', $application['application_status'])); ?>">
                        <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $application['application_status']))); ?>
                    </span>
                </div>
                
                <div class="app-number-highlight">
                    <strong style="font-size: 14px; color: #155724;">Application Number:</strong>
                    <div class="app-num">
                        <?php 
                            // Highlight the 'A' suffix
                            $appNum = $application['application_number'];
                            if (substr($appNum, -1) === 'A') {
                                echo substr($appNum, 0, -1);
                                echo '<span class="suffix">A</span>';
                            } else {
                                echo $appNum;
                            }
                        ?>
                    </div>
                    <?php if (substr($application['application_number'], -1) === 'A'): ?>
                    <p style="font-size: 12px; color: #856404; margin-top: 8px;">
                        ℹ️ The "A" suffix indicates this is an application. It will be removed once you're officially enrolled.
                    </p>
                    <?php endif; ?>
                </div>
                
                <div class="detail-row">
                    <span class="detail-label">Applicant Name:</span>
                    <span class="detail-value"><?php echo htmlspecialchars($application['first_name'] . ' ' . $application['last_name']); ?></span>
                </div>
                <div class="detail-row">
                    <span class="detail-label">Application Date:</span>
                    <span class="detail-value"><?php echo formatDate($application['application_date']); ?></span>
                </div>
                
                <?php if ($application['selected_college_id']): ?>
                <div class="college-highlight">
                    <strong>🏛️ Selected College Department:</strong>
                    <span style="font-size: 16px; color: #004085;">
                        <?php echo htmlspecialchars($application['selected_college_code'] . ' - ' . $application['selected_college_name']); ?>
                    </span>
                </div>
                <?php endif; ?>
                
                <div class="detail-row">
                    <span class="detail-label">1st Course Choice:</span>
                    <span class="detail-value"><?php echo htmlspecialchars($application['first_choice_code'] . ' - ' . $application['first_choice_name']); ?></span>
                </div>
                <?php if ($application['second_choice_course_id']): ?>
                <div class="detail-row">
                    <span class="detail-label">2nd Course Choice:</span>
                    <span class="detail-value"><?php echo htmlspecialchars($application['second_choice_code'] . ' - ' . $application['second_choice_name']); ?></span>
                </div>
                <?php endif; ?>
                <?php if ($application['third_choice_course_id']): ?>
                <div class="detail-row">
                    <span class="detail-label">3rd Course Choice:</span>
                    <span class="detail-value"><?php echo htmlspecialchars($application['third_choice_code'] . ' - ' . $application['third_choice_name']); ?></span>
                </div>
                <?php endif; ?>
                
                <?php if ($application['exam_status'] !== 'not_scheduled'): ?>
                <div class="exam-info-box <?php echo ($application['exam_status'] === 'passed') ? 'passed' : (($application['exam_status'] === 'failed') ? 'failed' : ''); ?>">
                    <strong>📝 Entrance Examination Information:</strong>
                    <?php if ($application['exam_scheduled']): ?>
                        <p><strong>Exam Date:</strong> <?php echo formatDate($application['exam_date']); ?></p>
                        <p><strong>Exam Time:</strong> <?php echo date('h:i A', strtotime($application['exam_time'])); ?></p>
                        <p><strong>Room:</strong> <?php echo htmlspecialchars($application['exam_room']); ?></p>
                        <?php if ($application['exam_batch']): ?>
                        <p><strong>Batch:</strong> <?php echo htmlspecialchars($application['exam_batch']); ?></p>
                        <?php endif; ?>
                    <?php endif; ?>
                    
                    <?php if ($application['exam_score'] !== null): ?>
                        <hr style="margin: 10px 0; border: none; border-top: 1px dashed #ccc;">
                        <p><strong>Exam Score:</strong> <?php echo number_format($application['exam_score'], 2); ?> / <?php echo number_format($application['exam_total_score'], 2); ?></p>
                        <?php if ($application['exam_passing_score']): ?>
                        <p><strong>Passing Score:</strong> <?php echo number_format($application['exam_passing_score'], 2); ?></p>
                        <?php endif; ?>
                        <p style="font-weight: bold; font-size: 16px; margin-top: 8px;">
                            <strong>Status:</strong> 
                            <span style="color: <?php echo ($application['exam_status'] === 'passed') ? '#28a745' : '#dc3545'; ?>;">
                                <?php echo ($application['exam_status'] === 'passed') ? '✅ PASSED' : '❌ FAILED'; ?>
                            </span>
                        </p>
                        <?php if ($application['grader_name']): ?>
                        <p style="font-size: 12px; color: #666; margin-top: 5px;">
                            Graded by: <?php echo htmlspecialchars($application['grader_name']); ?>
                        </p>
                        <?php endif; ?>
                    <?php elseif ($application['exam_status'] === 'scheduled'): ?>
                        <p style="color: #856404; margin-top: 10px;">⏳ Your exam is scheduled. Please arrive 15 minutes early.</p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                
                <?php if ($application['assigned_course_id']): ?>
                <div class="detail-row">
                    <span class="detail-label">Final Assigned Course:</span>
                    <span class="detail-value" style="font-weight: bold; color: #28a745;">
                        <?php echo htmlspecialchars($application['assigned_course_code'] . ' - ' . $application['assigned_course_name']); ?>
                    </span>
                </div>
                <?php endif; ?>
                
                <?php if ($application['assigned_section']): ?>
                <div class="detail-row">
                    <span class="detail-label">Assigned Section:</span>
                    <span class="detail-value" style="font-weight: bold; color: #007bff;">
                        <?php echo htmlspecialchars($application['assigned_section']); ?>
                    </span>
                </div>
                <?php endif; ?>

                <?php if (!empty($application['remarks']) && in_array($application['application_status'], ['declined', 'approved'])): ?>
                <div class="remarks-box <?php echo $application['application_status']; ?>">
                    <strong><?php echo ($application['application_status'] === 'declined') ? '❌ Reason for Decline' : '✅ Approval Remarks'; ?>:</strong>
                    <p style="margin-top: 5px;"><?php echo nl2br(htmlspecialchars($application['remarks'])); ?></p>
                </div>
                <?php endif; ?>
            </div>

            <div class="timeline-section">
                <h3>Application Timeline</h3>
                <div class="timeline">
                    <!-- Step 1: Submitted -->
                    <div class="timeline-item">
                        <span class="timeline-dot active"></span>
                        <div class="timeline-content">
                            <div class="timeline-title">✓ Application Submitted</div>
                            <div class="timeline-date"><?php echo formatDate($application['application_date']); ?></div>
                            <?php if ($application['selected_college_name']): ?>
                            <p style="margin-top: 8px; font-size: 13px; color: #555;">
                                Submitted to: <strong><?php echo htmlspecialchars($application['selected_college_name']); ?></strong>
                            </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <!-- Step 2: Exam Scheduled -->
                    <?php if ($application['exam_scheduled']): ?>
                    <div class="timeline-item">
                        <span class="timeline-dot active"></span>
                        <div class="timeline-content">
                            <div class="timeline-title">📅 Entrance Exam Scheduled</div>
                            <div class="timeline-date"><?php echo formatDate($application['exam_date']) . ' at ' . date('h:i A', strtotime($application['exam_time'])); ?></div>
                            <p style="margin-top: 5px; font-size: 13px; color: #555;">
                                Room: <strong><?php echo htmlspecialchars($application['exam_room']); ?></strong>
                            </p>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <!-- Step 3: Exam Result -->
                    <?php if ($application['exam_score'] !== null): ?>
                    <div class="timeline-item">
                        <span class="timeline-dot <?php echo ($application['exam_status'] === 'passed') ? 'success' : 'declined'; ?>"></span>
                        <div class="timeline-content">
                            <div class="timeline-title">
                                <?php echo ($application['exam_status'] === 'passed') ? '✅ Exam Passed' : '❌ Exam Failed'; ?>
                            </div>
                            <div class="timeline-date">
                                <?php echo !empty($application['exam_graded_at']) ? formatDate($application['exam_graded_at']) : 'Recently Graded'; ?>
                            </div>
                            <p style="font-size: 14px; margin-top: 8px;">
                                Score: <strong><?php echo number_format($application['exam_score'], 2); ?> / <?php echo number_format($application['exam_total_score'], 2); ?></strong>
                            </p>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <!-- Step 4: Under Review / Decision -->
                    <?php if (!empty($application['reviewed_at'])): ?>
                    <div class="timeline-item">
                        <span class="timeline-dot <?php echo ($application['application_status'] === 'declined') ? 'declined' : 'active'; ?>"></span>
                        <div class="timeline-content">
                            <div class="timeline-title">
                                <?php echo ($application['application_status'] === 'declined') ? '❌' : '👁️'; ?> 
                                Reviewed by Registrar
                            </div>
                            <div class="timeline-date"><?php echo formatDate($application['reviewed_at']); ?></div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Step 5: Final Decision -->
                    <?php if (in_array($application['application_status'], ['approved', 'declined', 'enrolled'])): ?>
                    <div class="timeline-item">
                        <span class="timeline-dot <?php echo ($application['application_status'] === 'declined') ? 'declined' : 'success'; ?>"></span>
                        <div class="timeline-content">
                            <div class="timeline-title">
                                <?php 
                                    if ($application['application_status'] === 'approved') {
                                        echo '✅ Application Approved';
                                    } elseif ($application['application_status'] === 'declined') {
                                        echo '❌ Application Declined';
                                    } elseif ($application['application_status'] === 'enrolled') {
                                        echo '🎓 Successfully Enrolled';
                                    }
                                ?>
                            </div>
                            <div class="timeline-date">
                                <?php echo !empty($application['reviewed_at']) ? formatDate($application['reviewed_at']) : 'Recently Updated'; ?>
                            </div>
                            <?php if ($application['application_status'] === 'declined' && !empty($application['remarks'])): ?>
                            <p style="font-size: 14px; color: #721c24; margin-top: 8px; padding: 8px; background: #f8d7da; border-radius: 4px;">
                                <strong>Reason:</strong> <?php echo nl2br(htmlspecialchars($application['remarks'])); ?>
                            </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <!-- Pending/Under Review -->
                    <div class="timeline-item">
                        <span class="timeline-dot"></span>
                        <div class="timeline-content">
                            <div class="timeline-title">⏳ Awaiting Registrar Review</div>
                            <div class="timeline-date">Expected within 5-7 business days</div>
                            <p style="font-size: 13px; color: #666; margin-top: 5px;">
                                Your application will be reviewed by the Registrar's Office
                            </p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Step 6: Enrollment Complete -->
                    <?php if ($application['application_status'] === 'enrolled'): ?>
                    <div class="timeline-item">
                        <span class="timeline-dot success"></span>
                        <div class="timeline-content">
                            <div class="timeline-title">🎉 Enrollment Complete</div>
                            <div class="timeline-date">
                                <?php echo !empty($application['enrollment_date']) ? formatDate($application['enrollment_date']) : 'Recently Enrolled'; ?>
                            </div>
                            <?php if (!empty($application['student_number'])): ?>
                            <p style="margin-top: 8px; font-weight: bold; color: #28a745;">
                                Student Number: <?php echo htmlspecialchars($application['student_number']); ?>
                            </p>
                            <p style="font-size: 12px; color: #666; margin-top: 5px;">
                                ℹ️ The "A" suffix has been removed from your application number
                            </p>
                            <?php endif; ?>
                            <?php if ($application['assigned_section']): ?>
                            <p style="margin-top: 5px;">
                                Section: <strong><?php echo htmlspecialchars($application['assigned_section']); ?></strong>
                            </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="back-link">
                <a href="track.php">🔙 Track Another Application</a> |
                <a href="apply.php">📝 Apply for Admission</a> |
                <a href="index.php">🏠 Back to Portal Home</a>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>