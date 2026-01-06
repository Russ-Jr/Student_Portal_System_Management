<?php
require_once '../config.php';
startSecureSession();

// ========== SECURE SESSION-BASED ACCESS ==========
if (!isset($_SESSION['last_application_number'])) {
    // No session variable = direct access blocked
    header('Location: apply.php');
    exit();
}

$applicationNumber = sanitize($_SESSION['last_application_number']);
unset($_SESSION['last_application_number']); // Consume immediately

$db = Database::getInstance();
$conn = $db->getConnection();

// ========== FETCH APPLICATION DETAILS ==========
$query = "SELECT sa.*, c.course_name, c.course_code, col.college_name, selected_col.college_name as selected_college_name
          FROM student_applications sa
          INNER JOIN courses c ON sa.first_choice_course_id = c.id
          INNER JOIN colleges col ON c.college_id = col.id
          INNER JOIN colleges selected_col ON sa.selected_college_id = selected_col.id
          WHERE sa.application_number = ?";

$stmt = $conn->prepare($query);
$stmt->bind_param("s", $applicationNumber);
$stmt->execute();
$result = $stmt->get_result();

if (!$result || $result->num_rows === 0) {
    // Application not found (should never happen)
    header('Location: apply.php');
    exit();
}

$application = $result->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Application Submitted - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f4f7f6;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }
        .container {
            background: white;
            padding: 40px;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.1);
            max-width: 700px;
            width: 100%;
            text-align: center;
        }
        .header {
            color: #28a745;
            font-size: 32px;
            margin-bottom: 10px;
        }
        .subheader {
            color: #6c757d;
            font-size: 18px;
            margin-bottom: 30px;
        }
        .app-number-box {
            background: #e9f7ef;
            color: #155724;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 30px;
            border: 1px solid #c3e6cb;
        }
        .app-number-box strong {
            display: block;
            font-size: 14px;
            margin-bottom: 5px;
        }
        .app-number {
            font-size: 36px;
            font-weight: bold;
            letter-spacing: 2px;
        }
        .app-number .suffix {
            color: #dc3545;
            font-size: 38px;
        }
        .details-box {
            text-align: left;
            margin-bottom: 30px;
            padding: 15px 0;
            border-top: 1px solid #eee;
            border-bottom: 1px solid #eee;
        }
        .details-box p {
            margin-bottom: 10px;
            font-size: 16px;
            color: #343a40;
        }
        .details-box strong {
            color: #007bff;
        }
        .college-highlight {
            background: #e7f3ff;
            border-left: 4px solid #007bff;
            padding: 15px;
            border-radius: 5px;
            margin: 15px 0;
            text-align: left;
        }
        .college-highlight strong {
            color: #004085;
            display: block;
            margin-bottom: 5px;
            font-size: 14px;
        }
        .college-highlight .college-name {
            font-size: 18px;
            color: #004085;
            font-weight: 600;
        }
        .contact-confirm {
            background: #e9f7ef;
            border-left: 4px solid #28a745;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
            text-align: left;
        }
        .contact-confirm strong {
            color: #155724;
        }
        .contact-confirm p {
            color: #155724;
            margin-top: 5px;
            font-size: 14px;
        }
        .email-sent-notice {
            background: #fff3cd;
            border-left: 4px solid #ffc107;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
            text-align: left;
        }
        .email-sent-notice strong {
            color: #856404;
        }
        .email-sent-notice p {
            color: #856404;
            margin-top: 5px;
            font-size: 14px;
        }
        .next-steps {
            text-align: left;
            margin-bottom: 30px;
        }
        .next-steps h4 {
            color: #343a40;
            margin-bottom: 15px;
            border-bottom: 2px solid #007bff;
            display: inline-block;
            padding-bottom: 5px;
        }
        .next-steps ul {
            list-style: none;
            padding: 0;
        }
        .next-steps ul li {
            background: #f8f9fa;
            padding: 10px;
            border-radius: 5px;
            margin-bottom: 8px;
            border-left: 5px solid #007bff;
            font-size: 15px;
        }
        .action-buttons {
            display: flex;
            justify-content: center;
            gap: 15px;
            margin-top: 30px;
        }
        .btn {
            padding: 10px 25px;
            border: none;
            border-radius: 5px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            transition: background-color 0.3s;
        }
        .btn-primary {
            background-color: #007bff;
            color: white;
        }
        .btn-primary:hover {
            background-color: #0056b3;
        }
        .btn-secondary {
            background-color: #6c757d;
            color: white;
        }
        .btn-secondary:hover {
            background-color: #5a6268;
        }
        .print-btn {
            margin-top: 20px;
        }
        .important-note {
            background: #f8d7da;
            border-left: 4px solid #dc3545;
            padding: 15px;
            border-radius: 5px;
            margin: 20px 0;
            text-align: left;
        }
        .important-note strong {
            color: #721c24;
            display: block;
            margin-bottom: 5px;
        }
        .important-note p {
            color: #721c24;
            font-size: 14px;
            margin: 0;
        }
        @media print {
            .action-buttons, .print-btn {
                display: none !important;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <h2 class="header">🎉 Application Submitted!</h2>
        <p class="subheader">Thank you for applying to <?php echo SITE_NAME; ?>. Keep this information for tracking.</p>

        <div class="app-number-box">
            <strong>YOUR APPLICATION NUMBER:</strong>
            <div class="app-number">
                <?php 
                    // Split the application number to highlight the 'A' suffix
                    $appNumberParts = str_split($applicationNumber);
                    $lastChar = array_pop($appNumberParts);
                    echo implode('', $appNumberParts);
                ?>
                <span class="suffix"><?php echo $lastChar; ?></span>
            </div>
        </div>

        <div class="important-note">
            <strong>📌 Important: Application Number Indicator</strong>
            <p>Your application number ends with "<strong>A</strong>" which means it's still under processing. This will be removed and converted to your official student number once you're approved and enrolled.</p>
        </div>

        <div class="details-box">
            <p><strong>Applicant Name:</strong> <?php echo htmlspecialchars($application['first_name'] . ' ' . $application['last_name']); ?></p>
            <p><strong>1st Choice Course:</strong> <?php echo htmlspecialchars($application['course_code'] . ' - ' . $application['course_name']); ?></p>
        </div>

        <div class="college-highlight">
            <strong>🏛️ Selected College Department:</strong>
            <div class="college-name"><?php echo htmlspecialchars($application['selected_college_name']); ?></div>
            <p style="font-size: 13px; color: #666; margin-top: 8px;">Your application will be reviewed by the Registrar's Office</p>
        </div>

        <div class="contact-confirm">
            <strong>✅ Contact Information Confirmed</strong>
            <p>
                <strong>Email:</strong> <?php echo htmlspecialchars($application['email']); ?><br>
                <strong>Mobile:</strong> <?php echo htmlspecialchars($application['mobile_number']); ?>
            </p>
        </div>

        <div class="email-sent-notice">
            <strong>📧 Confirmation Email Sent</strong>
            <p>A confirmation email with your application details has been sent to <strong><?php echo htmlspecialchars($application['email']); ?></strong>. Please check your inbox (and spam folder).</p>
        </div>

        <div class="next-steps">
            <h4>Next Steps</h4>
            <ul>
                <li><strong>📧 Check your email</strong> - Confirmation email with application details sent</li>
                <li><strong>📞 Keep your phone accessible</strong> - You may receive updates via SMS or call</li>
                <li><strong>⏳ Wait for Registrar review</strong> - Your application will be reviewed within 5-7 business days</li>
                <li><strong>📝 Examination scheduling</strong> - If qualified, you'll be notified about your entrance exam schedule</li>
                <li><strong>🔍 Track your status</strong> - Use the tracking page with your application number anytime</li>
                <li><strong>📚 Prepare for enrollment</strong> - If you pass the exam, you'll receive enrollment instructions</li>
            </ul>
        </div>
        
        <div class="action-buttons">
            <a href="track.php?app_number=<?php echo urlencode($applicationNumber); ?>" class="btn btn-primary">
                🔎 Track Application
            </a>
            <a href="apply.php" class="btn btn-secondary">
                📝 New Application
            </a>
        </div>
        
        <button onclick="window.print()" class="btn btn-secondary print-btn">
            🖨️ Print This Page
        </button>
    </div>
</body>
</html>