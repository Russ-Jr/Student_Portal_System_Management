<?php
require_once '../config.php';
startSecureSession();

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require '../PHPMailer/src/Exception.php';
require '../PHPMailer/src/PHPMailer.php';
require '../PHPMailer/src/SMTP.php';

$db = Database::getInstance();
$conn = $db->getConnection();

$message = '';
$messageType = '';

// Fetch active colleges for dropdown
$collegesQuery = "SELECT id, college_code, college_name 
                  FROM colleges 
                  WHERE is_active = 1 
                  ORDER BY college_name";
$collegesResult = $db->query($collegesQuery);
$colleges = [];
while ($row = $collegesResult->fetch_assoc()) {
    $colleges[] = $row;
}

// Fetch all courses grouped by college (for dynamic loading)
$coursesQuery = "SELECT c.id, c.course_code, c.course_name, c.college_id, col.college_name 
                 FROM courses c 
                 INNER JOIN colleges col ON c.college_id = col.id
                 WHERE c.is_active = 1 
                 ORDER BY col.college_name, c.course_name";
$coursesResult = $db->query($coursesQuery);
$allCourses = [];
while ($row = $coursesResult->fetch_assoc()) {
    $allCourses[$row['college_id']][] = $row;
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_application'])) {
    $strand = $_POST['senior_high_strand'];
    $selectedCollegeId = $_POST['selected_college'];
    
    // Get college code for selected college
    $collegeQuery = "SELECT college_code FROM colleges WHERE id = ?";
    $stmt = $conn->prepare($collegeQuery);
    $stmt->bind_param("i", $selectedCollegeId);
    $stmt->execute();
    $collegeResult = $stmt->get_result();
    $collegeCode = $collegeResult->fetch_assoc()['college_code'];
    
    // Validate if selected college is allowed for strand
    if (!in_array($collegeCode, STRAND_COLLEGE_MAPPING[$strand])) {
        $message = "Selected college is not compatible with your SHS strand.";
        $messageType = "error";
        // Handle error...
    }
    $conn->begin_transaction();
    
    try {
        // ========== 1. GENERATE UNIQUE APPLICATION NUMBER WITH 'A' SUFFIX ==========
        $year = date('Y');
        $appNumberQuery = "SELECT application_number FROM student_applications 
                          WHERE application_number LIKE ? 
                          ORDER BY id DESC LIMIT 1 FOR UPDATE";
        $stmt = $conn->prepare($appNumberQuery);
        $yearLike = $year . '-%A';
        $stmt->bind_param("s", $yearLike);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $newNumber = '00001';
        if ($result->num_rows > 0) {
            $lastApp = $result->fetch_assoc();
            // Extract number part (remove year, dash, and 'A')
            $lastAppNumber = $lastApp['application_number'];
            $lastNumber = intval(substr($lastAppNumber, 5, 5)); // Get middle 5 digits
            $newNumber = str_pad($lastNumber + 1, 5, '0', STR_PAD_LEFT);
        }
        $applicationNumber = $year . '-' . $newNumber . 'A'; // Add 'A' suffix
        $stmt->close();

        // ========== 2. PROCESS FILE UPLOADS ==========
        $uploadedFiles = [];
        $fileConfig = [
            'photo' => ['dir' => 'uploads/', 'required' => true],
            'birth_certificate' => ['dir' => 'psa/', 'required' => true],
            'grade_10_card' => ['dir' => 'report_card/Gr10/', 'required' => true],
            'grade_11_card' => ['dir' => 'report_card/Gr11/', 'required' => true],
            'grade_12_card' => ['dir' => 'report_card/Gr12/', 'required' => true],
            'good_moral' => ['dir' => 'good_moral/', 'required' => true],
            'form_137' => ['dir' => 'form137/', 'required' => false]
        ];

        $baseDir = __DIR__ . '/../';
        
        foreach ($fileConfig as $fieldName => $config) {
            $dbColumn = $fieldName . '_path';
            $fullDir = $baseDir . $config['dir'];
            
            if (!is_dir($fullDir)) {
                if (!mkdir($fullDir, 0755, true)) {
                    throw new Exception("Failed to create directory: {$config['dir']}");
                }
            }
            
            if (isset($_FILES[$fieldName]) && $_FILES[$fieldName]['error'] === UPLOAD_ERR_OK) {
                $file = $_FILES[$fieldName];
                $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                
                if ($file['size'] > MAX_FILE_SIZE) {
                    throw new Exception("File '{$file['name']}' exceeds 5MB limit.");
                }
                if (!in_array($ext, ALLOWED_EXTENSIONS)) {
                    throw new Exception("Invalid file type for '{$file['name']}'. Only PDF, JPG, PNG allowed.");
                }
                
                $newFileName = $applicationNumber . '_' . $fieldName . '.' . $ext;
                $targetPath = $fullDir . $newFileName;
                
                if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
                    throw new Exception("Failed to upload '{$file['name']}'.");
                }
                
                $uploadedFiles[$dbColumn] = $config['dir'] . $newFileName;
            } else {
                if ($config['required']) {
                    throw new Exception("Required document '{$fieldName}' is missing.");
                }
                $uploadedFiles[$dbColumn] = null;
            }
        }

        // ========== 3. SANITIZE AND PREPARE DATA ==========
        $postData = sanitize($_POST);
        
        // Get selected college ID
        $selectedCollegeId = (int)$postData['selected_college'];
        
        // Get course choices and their college IDs
        $courseChoices = [
            'first' => (int)$postData['first_choice_course'],
            'second' => !empty($postData['second_choice_course']) ? (int)$postData['second_choice_course'] : null,
            'third' => !empty($postData['third_choice_course']) ? (int)$postData['third_choice_course'] : null
        ];
        
        // Get college IDs for each course
        $collegeIds = ['first' => null, 'second' => null, 'third' => null];
        foreach ($courseChoices as $key => $courseId) {
            if ($courseId) {
                $stmt = $conn->prepare("SELECT college_id FROM courses WHERE id = ?");
                $stmt->bind_param("i", $courseId);
                $stmt->execute();
                $result = $stmt->get_result();
                if ($row = $result->fetch_assoc()) {
                    $collegeIds[$key] = $row['college_id'];
                }
                $stmt->close();
            }
        }

        // Calculate general average
        $g10 = !empty($postData['grade_10_average']) ? floatval($postData['grade_10_average']) : null;
        $g11 = !empty($postData['grade_11_average']) ? floatval($postData['grade_11_average']) : null;
        $g12 = !empty($postData['grade_12_average']) ? floatval($postData['grade_12_average']) : null;
        
        $gradesArray = array_filter([$g10, $g11, $g12], fn($v) => !is_null($v));
        $genAvg = count($gradesArray) > 0 ? round(array_sum($gradesArray) / count($gradesArray), 2) : null;

        // ========== 4. INSERT APPLICATION WITH SELECTED COLLEGE ==========
        $sql = "INSERT INTO student_applications (
            application_number, selected_college_id, first_name, middle_name, last_name, suffix, 
            date_of_birth, place_of_birth, gender, civil_status, nationality, religion,
            email, mobile_number, telephone_number, current_address, permanent_address,
            emergency_contact_name, emergency_contact_relationship, emergency_contact_number, emergency_contact_address,
            father_name, father_occupation, father_contact, 
            mother_name, mother_occupation, mother_contact,
            guardian_name, guardian_relationship, guardian_contact,
            elementary_school, elementary_address, elementary_year_graduated,
            junior_high_school, junior_high_address, junior_high_year_graduated,
            senior_high_school, senior_high_address, senior_high_year_graduated, 
            senior_high_track, senior_high_strand,
            grade_10_average, grade_11_average, grade_12_average, general_average,
            first_choice_college_id, first_choice_course_id,
            second_choice_college_id, second_choice_course_id,
            third_choice_college_id, third_choice_course_id,
            photo_path, birth_certificate_path, grade_10_card_path, 
            grade_11_card_path, grade_12_card_path, good_moral_path, form_137_path,
            application_status
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)";

        $stmt = $conn->prepare($sql);
        
        $status = 'pending';
        $stmt->bind_param(
            "sisssssssssssssssssssssssssssssssssssssssddddiiiiiissssssss",
            $applicationNumber,
            $selectedCollegeId,
            $postData['first_name'], $postData['middle_name'], $postData['last_name'], $postData['suffix'],
            $postData['date_of_birth'], $postData['place_of_birth'], $postData['gender'], 
            $postData['civil_status'], $postData['nationality'], $postData['religion'],
            $postData['email'], $postData['mobile_number'], $postData['telephone_number'],
            $postData['current_address'], $postData['permanent_address'],
            $postData['emergency_contact_name'], $postData['emergency_contact_relationship'],
            $postData['emergency_contact_number'], $postData['emergency_contact_address'],
            $postData['father_name'], $postData['father_occupation'], $postData['father_contact'],
            $postData['mother_name'], $postData['mother_occupation'], $postData['mother_contact'],
            $postData['guardian_name'], $postData['guardian_relationship'], $postData['guardian_contact'],
            $postData['elementary_school'], $postData['elementary_address'], $postData['elementary_year_graduated'],
            $postData['junior_high_school'], $postData['junior_high_address'], $postData['junior_high_year_graduated'],
            $postData['senior_high_school'], $postData['senior_high_address'], $postData['senior_high_year_graduated'],
            $postData['senior_high_track'], $postData['senior_high_strand'],
            $g10, $g11, $g12, $genAvg,
            $collegeIds['first'], $courseChoices['first'],
            $collegeIds['second'], $courseChoices['second'],
            $collegeIds['third'], $courseChoices['third'],
            $uploadedFiles['photo_path'], $uploadedFiles['birth_certificate_path'],
            $uploadedFiles['grade_10_card_path'], $uploadedFiles['grade_11_card_path'],
            $uploadedFiles['grade_12_card_path'], $uploadedFiles['good_moral_path'],
            $uploadedFiles['form_137_path'],
            $status
        );

        if ($stmt->execute()) {
            $applicationId = $conn->insert_id;
            
            // ========== 5. SEND EMAIL NOTIFICATION (Using PHPMailer via SMTP) ==========
            $applicantName = $postData['first_name'] . ' ' . $postData['last_name'];
            $applicantEmail = $postData['email'];
            
            // Get college name for email
            $collegeQuery = "SELECT college_name FROM colleges WHERE id = ?";
            $collegeStmt = $conn->prepare($collegeQuery);
            $collegeStmt->bind_param("i", $selectedCollegeId);
            $collegeStmt->execute();
            $collegeResult = $collegeStmt->get_result();
            $collegeName = $collegeResult->fetch_assoc()['college_name'] ?? 'Selected College';
            $collegeStmt->close();
            
            $emailSubject = "Application Confirmation - " . SITE_NAME;
            $emailBody = "
                <html>
                <body style='font-family: Arial, sans-serif;'>
                    <h2 style='color: #007bff;'>Application Submitted Successfully!</h2>
                    <p>Dear <strong>{$applicantName}</strong>,</p>
                    <p>Thank you for applying to <strong>" . SITE_NAME . "</strong>.</p>
                    
                    <div style='background: #f8f9fa; padding: 15px; border-left: 4px solid #28a745; margin: 20px 0;'>
                        <h3 style='margin-top: 0;'>Your Application Details:</h3>
                        <p><strong>Application Number:</strong> <span style='font-size: 18px; color: #28a745;'>{$applicationNumber}</span></p>
                        <p><strong>Selected College:</strong> {$collegeName}</p>
                        <p><strong>Application Date:</strong> " . date('F d, Y') . "</p>
                    </div>
                    
                    <p><strong>Next Steps:</strong></p>
                    <ul>
                        <li>Your application will be reviewed by the Registrar's Office (status: Pending).</li>
                        <li>You will receive email updates about your examination schedule and final status.</li>
                        <li>Track your application status at any time using your application number.</li>
                    </ul>
                    
                    <p style='color: #dc3545;'><strong>Important:</strong> Please save your application number for future reference.</p>
                    
                    <p>If you have any questions, please contact our Registrar's Office.</p>
                    
                    <p>Best regards,<br><strong>" . SITE_NAME . " Admissions</strong></p>
                </body>
                </html>
            ";
            
            // --- PHPMailer SMTP Implementation ---
            $mail = new PHPMailer(true);
            $emailStatus = 'failed'; // Default status for log

            try {
                // Server settings from config.php
                $mail->isSMTP();
                $mail->Host       = MAIL_HOST;       // 'mail.ndasphilsinc.com'
                $mail->SMTPAuth   = true;            
                $mail->Username   = MAIL_USER;       // 'russel@ndasphilsinc.com'
                $mail->Password   = MAIL_PASS;       // 'RusselNDAS2025'
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS; // Use SMTPS (SSL)
                $mail->Port       = 465;             // Standard port for SMTPS

                // Sender and Recipient
                $mail->setFrom(MAIL_USER, SITE_NAME . ' Admissions');
                $mail->addAddress($applicantEmail, $applicantName); 

                // Content
                $mail->isHTML(true);
                $mail->Subject = $emailSubject;
                $mail->Body    = $emailBody;
                $mail->AltBody = strip_tags($emailBody); 

                $mail->send();
                $emailStatus = 'sent';
            } catch (Exception $e) {
                // Log the PHPMailer error (optional: to a system log file)
                error_log("PHPMailer Error for application {$applicationNumber}: {$mail->ErrorInfo}");
                $emailStatus = 'failed';
            }
            // --- End PHPMailer Implementation ---
            
            // Log email attempt (whether sent or failed)
            $emailLogSql = "INSERT INTO email_logs (recipient_email, recipient_name, subject, body, email_type, application_id, status) 
                            VALUES (?, ?, ?, ?, 'application_confirmation', ?, ?)";
            $emailLogStmt = $conn->prepare($emailLogSql);
            // $emailBody is long, use the short version for logging if possible, but keeping $emailBody here:
            $emailLogStmt->bind_param("ssssis", $applicantEmail, $applicantName, $emailSubject, $emailBody, $applicationId, $emailStatus);
            $emailLogStmt->execute();
            $emailLogStmt->close();
            
            // Finalize transaction and redirect
            $conn->commit();
            $_SESSION['last_application_number'] = $applicationNumber;
            header('Location: success.php');
            exit();
        } else {
            throw new Exception("Database insertion failed: " . $stmt->error);
        }

    } catch (Exception $e) {
        $conn->rollback();
        
        foreach ($uploadedFiles as $path) {
            if ($path && file_exists('../' . $path)) {
                unlink('../' . $path);
            }
        }
        
        $message = "Application submission failed: " . $e->getMessage();
        $messageType = 'error';
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Admission Application - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; padding: 20px;  }
        .container { max-width: 900px; margin: 0 auto; }
        .header { background: white; padding: 30px; border-radius: 10px 10px 0 0; text-align: center; box-shadow: 0 2px 10px rgba(0,0,0,0.1);  }
        .header h1 { color: #333; font-size: 28px; margin-bottom: 10px; }
        .header p { color: #666; font-size: 16px; }
        .progress-bar { background: white; padding: 20px 30px; display: flex; justify-content: space-between; border-left: 1px solid #e0e0e0; border-right: 1px solid #e0e0e0;  }
        .progress-step { flex: 1; text-align: center; position: relative; padding: 10px;  }
        .progress-step:not(:last-child)::after { content: ''; position: absolute; top: 20px; right: -50%; width: 100%; height: 2px; background: #e0e0e0; z-index: 1;  }
        .progress-step.active .step-number { background: #667eea; color: white; }
        .progress-step.completed .step-number { background: #27ae60; color: white; }
        .progress-step.completed:not(:last-child)::after { background: #27ae60; }
        .step-number { width: 40px; height: 40px; border-radius: 50%; background: #e0e0e0; color: #999; display: inline-flex; align-items: center; justify-content: center; font-weight: bold; margin-bottom: 5px; position: relative; z-index: 2;  }
        .step-label { font-size: 12px; color: #666; }
        .form-container { background: white; padding: 30px; border-radius: 0 0 10px 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1);  }
        .form-section { display: none; }
        .form-section.active { display: block; }
        .section-title { font-size: 22px; color: #333; margin-bottom: 20px; padding-bottom: 10px; border-bottom: 2px solid #667eea;  }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; margin-bottom: 20px;  }
        .form-group { margin-bottom: 20px; }
        .form-group.full-width { grid-column: 1 / -1; }
        .form-group label { display: block; margin-bottom: 8px; color: #333; font-weight: 500; font-size: 14px;  }
        .required { color: #e74c3c; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 12px; border: 2px solid #e0e0e0; border-radius: 5px; font-size: 14px; transition: border-color 0.3s;  }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #667eea;  }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-buttons { display: flex; gap: 15px; justify-content: space-between; margin-top: 30px; padding-top: 20px; border-top: 1px solid #e0e0e0;  }
        .btn { padding: 12px 30px; border-radius: 8px; border: none; font-size: 16px; font-weight: 600; cursor: pointer; transition: all 0.3s;  }
        .btn-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white;  }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);  }
        .btn-secondary { background: #f8f9fa; color: #333; border: 2px solid #e0e0e0;  }
        .btn-secondary:hover { background: #e9ecef; }
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px;  }
        .alert-error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb;  }
        .info-box { background: #e7f3ff; border-left: 4px solid #2196F3; padding: 15px; margin-bottom: 20px; border-radius: 5px;  }
        .info-box h4 { margin-bottom: 10px; color: #0c5460; }
        .help-text { font-size: 12px; color: #999; margin-top: 5px; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🎓 Student Admission Application</h1>
            <p>Welcome! Please fill out all required information carefully.</p>
        </div>
        
        <div class="progress-bar">
            <div class="progress-step active" id="progress-1"><div class="step-number">1</div><div class="step-label">Personal</div></div>
            <div class="progress-step" id="progress-2"><div class="step-number">2</div><div class="step-label">Contact</div></div>
            <div class="progress-step" id="progress-3"><div class="step-number">3</div><div class="step-label">Family</div></div>
            <div class="progress-step" id="progress-4"><div class="step-number">4</div><div class="step-label">Education</div></div>
            <div class="progress-step" id="progress-5"><div class="step-number">5</div><div class="step-label">Course</div></div>
            <div class="progress-step" id="progress-6"><div class="step-number">6</div><div class="step-label">Documents</div></div>
        </div>
        
        <div class="form-container">
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
            <?php endif; ?>
            
            <form method="POST" action="apply.php" id="applicationForm" enctype="multipart/form-data">
                <!-- Steps 1-4 remain the same as original -->
                <!-- Step 1: Personal Information -->
                <div class="form-section active" id="step-1">
                    <h2 class="section-title">Personal Information</h2>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>First Name <span class="required">*</span></label>
                            <input type="text" name="first_name" required>
                        </div>
                        <div class="form-group">
                            <label>Middle Name</label>
                            <input type="text" name="middle_name">
                        </div>
                        <div class="form-group">
                            <label>Last Name <span class="required">*</span></label>
                            <input type="text" name="last_name" required>
                        </div>
                        <div class="form-group">
                            <label>Suffix</label>
                            <select name="suffix">
                                <option value="">None</option>
                                <option value="Jr.">Jr.</option>
                                <option value="Sr.">Sr.</option>
                                <option value="II">II</option>
                                <option value="III">III</option>
                                <option value="IV">IV</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Date of Birth <span class="required">*</span></label>
                            <input type="date" name="date_of_birth" required>
                        </div>
                        <div class="form-group">
                            <label>Place of Birth</label>
                            <input type="text" name="place_of_birth" placeholder="City, Province">
                        </div>
                        <div class="form-group">
                            <label>Gender <span class="required">*</span></label>
                            <select name="gender" required>
                                <option value="">Select Gender</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Civil Status <span class="required">*</span></label>
                            <select name="civil_status" required>
                                <option value="Single">Single</option>
                                <option value="Married">Married</option>
                                <option value="Widowed">Widowed</option>
                                <option value="Separated">Separated</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Nationality <span class="required">*</span></label>
                            <input type="text" name="nationality" value="Filipino" required>
                        </div>
                        <div class="form-group">
                            <label>Religion</label>
                            <input type="text" name="religion" placeholder="Optional">
                        </div>
                    </div>
                    <div class="form-buttons">
                        <div></div>
                        <button type="button" class="btn btn-primary" onclick="nextStep(1)">Next →</button>
                    </div>
                </div>
                
                <!-- Step 2: Contact Information -->
                <div class="form-section" id="step-2">
                    <h2 class="section-title">Contact Information</h2>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Email Address <span class="required">*</span></label>
                            <input type="email" name="email" required placeholder="your.email@example.com">
                        </div>
                        <div class="form-group">
                            <label>Mobile Number <span class="required">*</span></label>
                            <input type="tel" name="mobile_number" required placeholder="09XX XXX XXXX" pattern="[0-9]{11}">
                        </div>
                        <div class="form-group">
                            <label>Telephone Number</label>
                            <input type="tel" name="telephone_number" placeholder="Optional">
                        </div>
                    </div>
                    <div class="form-group full-width">
                        <label>Current Address <span class="required">*</span></label>
                        <textarea name="current_address" required></textarea>
                    </div>
                    <div class="form-group full-width">
                        <label>Permanent Address <span class="required">*</span></label>
                        <textarea name="permanent_address" required></textarea>
                    </div>
                    <div class="info-box">
                        <h4>📞 Emergency Contact</h4>
                        <p>Provide someone we can contact in emergencies</p>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Contact Name <span class="required">*</span></label>
                            <input type="text" name="emergency_contact_name" required>
                        </div>
                        <div class="form-group">
                            <label>Relationship <span class="required">*</span></label>
                            <input type="text" name="emergency_contact_relationship" required>
                        </div>
                        <div class="form-group">
                            <label>Contact Number <span class="required">*</span></label>
                            <input type="tel" name="emergency_contact_number" required pattern="[0-9]{11}">
                        </div>
                    </div>
                    <div class="form-group full-width">
                        <label>Emergency Contact Address</label>
                        <textarea name="emergency_contact_address"></textarea>
                    </div>
                    <div class="form-buttons">
                        <button type="button" class="btn btn-secondary" onclick="prevStep(2)">← Previous</button>
                        <button type="button" class="btn btn-primary" onclick="nextStep(2)">Next →</button>
                    </div>
                </div>
                
                <!-- Step 3: Family Information -->
                <div class="form-section" id="step-3">
                    <h2 class="section-title">Family Information</h2>
                    <h3 style="margin: 20px 0 15px 0;">Father's Information</h3>
                    <div class="form-grid">
                        <div class="form-group"><label>Father's Name</label><input type="text" name="father_name"></div>
                        <div class="form-group"><label>Occupation</label><input type="text" name="father_occupation"></div>
                        <div class="form-group"><label>Contact</label><input type="tel" name="father_contact"></div>
                    </div>
                    <h3 style="margin: 20px 0 15px 0;">Mother's Information</h3>
                    <div class="form-grid">
                        <div class="form-group"><label>Mother's Name</label><input type="text" name="mother_name"></div>
                        <div class="form-group"><label>Occupation</label><input type="text" name="mother_occupation"></div>
                        <div class="form-group"><label>Contact</label><input type="tel" name="mother_contact"></div>
                    </div>
                    <h3 style="margin: 20px 0 15px 0;">Guardian's Information (if applicable)</h3>
                    <div class="form-grid">
                        <div class="form-group"><label>Guardian's Name</label><input type="text" name="guardian_name"></div>
                        <div class="form-group"><label>Relationship</label><input type="text" name="guardian_relationship"></div>
                        <div class="form-group"><label>Contact</label><input type="tel" name="guardian_contact"></div>
                    </div>
                    <div class="form-buttons">
                        <button type="button" class="btn btn-secondary" onclick="prevStep(3)">← Previous</button>
                        <button type="button" class="btn btn-primary" onclick="nextStep(3)">Next →</button>
                    </div>
                </div>
                
                <!-- Step 4: Education -->
                <div class="form-section" id="step-4">
                    <h2 class="section-title">Educational Background</h2>
                    <h3 style="color: #667eea; margin: 15px 0;">Elementary</h3>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>School Name <span class="required">*</span></label>
                            <input type="text" name="elementary_school" required>
                        </div>
                        <div class="form-group">
                            <label>Year Graduated <span class="required">*</span></label>
                            <input type="number" name="elementary_year_graduated" required min="2000" max="<?php echo date('Y'); ?>">
                        </div>
                    </div>
                    <div class="form-group full-width">
                        <label>School Address <span class="required">*</span></label>
                        <textarea name="elementary_address" required></textarea>
                    </div>
                    
                    <h3 style="color: #667eea; margin: 15px 0;">Junior High School</h3>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>School Name <span class="required">*</span></label>
                            <input type="text" name="junior_high_school" required>
                        </div>
                        <div class="form-group">
                            <label>Year Graduated <span class="required">*</span></label>
                            <input type="number" name="junior_high_year_graduated" required min="2000" max="<?php echo date('Y'); ?>">
                        </div>
                    </div>
                    <div class="form-group full-width">
                        <label>School Address <span class="required">*</span></label>
                        <textarea name="junior_high_address" required></textarea>
                    </div>
                    
                    <h3 style="color: #667eea; margin: 15px 0;">Senior High School</h3>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>School Name <span class="required">*</span></label>
                            <input type="text" name="senior_high_school" required>
                        </div>
                        <div class="form-group">
                            <label>Year Graduated <span class="required">*</span></label>
                            <input type="number" name="senior_high_year_graduated" required min="2016" max="<?php echo date('Y'); ?>">
                        </div>
                        <div class="form-group">
                            <label>Track <span class="required">*</span></label>
                            <select name="senior_high_track" required id="senior_high_track">
                                <option value="">Select Track</option>
                                <option value="Academic">Academic</option>
                                <option value="TVL">TVL (Technical-Vocational-Livelihood)</option>
                                <option value="Arts & Design">Arts & Design</option>
                                <option value="Sports">Sports</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Strand <span class="required">*</span></label>
                            <select name="senior_high_strand" required id="senior_high_strand" onchange="filterCollegesByStrand()">
                                <option value="">Select Strand</option>
                                <option value="STEM">STEM (Science, Technology, Engineering, and Mathematics)</option>
                                <option value="ABM">ABM (Accountancy, Business and Management)</option>
                                <option value="HUMSS">HUMSS (Humanities and Social Sciences)</option>
                                <option value="GAS">GAS (General Academic Strand)</option>
                                <option value="ICT">ICT (Information and Communications Technology)</option>
                                <option value="HE">HE (Home Economics)</option>
                            </select>
                            <div class="help-text">Your college choices will be based on your strand</div>
                        </div>
                    </div>
                    <div class="form-group full-width">
                        <label>School Address <span class="required">*</span></label>
                        <textarea name="senior_high_address" required></textarea>
                    </div>
                    
                    <div class="info-box">
                        <h4>📊 Academic Grades</h4>
                        <p>Enter your general average per grade level (75-100)</p>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Grade 10 Average <span class="required">*</span></label>
                            <input type="number" name="grade_10_average" required min="75" max="100" step="0.01">
                        </div>
                        <div class="form-group">
                            <label>Grade 11 Average <span class="required">*</span></label>
                            <input type="number" name="grade_11_average" required min="75" max="100" step="0.01">
                        </div>
                        <div class="form-group">
                            <label>Grade 12 Average <span class="required">*</span></label>
                            <input type="number" name="grade_12_average" required min="75" max="100" step="0.01">
                        </div>
                    </div>
                    <div class="form-buttons">
                        <button type="button" class="btn btn-secondary" onclick="prevStep(4)">← Previous</button>
                        <button type="button" class="btn btn-primary" onclick="nextStep(4)">Next →</button>
                    </div>
                </div>
                
                <!-- Step 5: Course Selection (College First) -->
                <div class="form-section" id="step-5">
                    <h2 class="section-title">Course Selection</h2>
                    <div class="info-box">
                        <h4>🎯 Choose Your College & Program</h4>
                        <p><strong>Step 1:</strong> Select your preferred college department first<br>
                        <strong>Step 2:</strong> Then select up to 3 course choices from that college</p>
                    </div>
                    
                    <div class="form-group">
                        <label>Select College Department <span class="required">*</span></label>
                        <select name="selected_college" id="selected_college" required onchange="filterCourses()">
                            <option value="">Select your strand first</option>
                        </select>
                        <div class="help-text">Your application will be reviewed by the Registrar's Office</div>
                    </div>

                    <div id="course-selection-area" style="display: none; margin-top: 20px; padding-top: 20px; border-top: 2px dashed #e0e0e0;">
                        <div class="form-group">
                            <label>First Choice Course <span class="required">*</span></label>
                            <select name="first_choice_course" id="first_choice_course" required disabled>
                                <option value="">Select college first</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Second Choice Course (Optional)</label>
                            <select name="second_choice_course" id="second_choice_course" disabled>
                                <option value="">Select college first</option>
                            </select>
                            <div class="help-text">Alternative if first choice is full</div>
                        </div>
                        <div class="form-group">
                            <label>Third Choice Course (Optional)</label>
                            <select name="third_choice_course" id="third_choice_course" disabled>
                                <option value="">Select college first</option>
                            </select>
                            <div class="help-text">Additional alternative option</div>
                        </div>
                    </div>
                    
                    <div class="form-buttons">
                        <button type="button" class="btn btn-secondary" onclick="prevStep(5)">← Previous</button>
                        <button type="button" class="btn btn-primary" onclick="nextStep(5)">Next →</button>
                    </div>
                </div>
                
                <!-- Step 6: Document Uploads -->
                <div class="form-section" id="step-6">
                    <h2 class="section-title">Document Uploads</h2>
                    <div class="info-box">
                        <h4>📄 Required Documents</h4>
                        <p>Upload clear copies of all documents. Max 5MB per file. Allowed: PDF, JPG, PNG</p>
                    </div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>2x2 ID Photo <span class="required">*</span></label>
                            <input type="file" name="photo" accept=".jpg,.jpeg,.png" required>
                        </div>
                        <div class="form-group">
                            <label>Birth Certificate (PSA) <span class="required">*</span></label>
                            <input type="file" name="birth_certificate" accept=".pdf,.jpg,.jpeg,.png" required>
                        </div>
                        <div class="form-group">
                            <label>Grade 10 Report Card <span class="required">*</span></label>
                            <input type="file" name="grade_10_card" accept=".pdf,.jpg,.jpeg,.png" required>
                        </div>
                        <div class="form-group">
                            <label>Grade 11 Report Card <span class="required">*</span></label>
                            <input type="file" name="grade_11_card" accept=".pdf,.jpg,.jpeg,.png" required>
                        </div>
                        <div class="form-group">
                            <label>Grade 12 Report Card <span class="required">*</span></label>
                            <input type="file" name="grade_12_card" accept=".pdf,.jpg,.jpeg,.png" required>
                        </div>
                        <div class="form-group">
                            <label>Good Moral Certificate <span class="required">*</span></label>
                            <input type="file" name="good_moral" accept=".pdf,.jpg,.jpeg,.png" required>
                        </div>
                        <div class="form-group">
                            <label>Form 137 (Optional)</label>
                            <input type="file" name="form_137" accept=".pdf,.jpg,.jpeg,.png">
                        </div>
                    </div>
                    <div style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; margin: 20px 0; border-radius: 5px;">
                        <h4 style="color: #856404; margin-bottom: 10px;">⚠️ Before Submitting</h4>
                        <ul style="margin-left: 20px; color: #856404; line-height: 1.8;">
                            <li>Review all information for accuracy</li>
                            <li>Ensure all required documents are uploaded</li>
                            <li>Double-check your email and mobile number</li>
                            <li>Save your application number (ends with "A") after submission</li>
                        </ul>
                    </div>
                    <div class="form-buttons">
                        <button type="button" class="btn btn-secondary" onclick="prevStep(6)">← Previous</button>
                        <button type="submit" name="submit_application" class="btn btn-primary" 
                                onclick="return confirm('Submit application? Please review all information.')">
                            ✓ Submit Application
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    
    <script>
        // Store courses data from PHP
        const coursesData = <?php echo json_encode($allCourses); ?>;
        
        let currentStep = 1;
        const totalSteps = 6;
        
        function showStep(step) {
            document.querySelectorAll('.form-section').forEach(s => s.classList.remove('active'));
            document.querySelector('#step-' + step).classList.add('active');
            
            for (let i = 1; i <= totalSteps; i++) {
                const progress = document.querySelector('#progress-' + i);
                if (i < step) {
                    progress.classList.add('completed');
                    progress.classList.remove('active');
                } else if (i === step) {
                    progress.classList.add('active');
                    progress.classList.remove('completed');
                } else {
                    progress.classList.remove('active', 'completed');
                }
            }
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
        
        function nextStep(step) {
            const section = document.querySelector('#step-' + step);
            const inputs = section.querySelectorAll('input[required], select[required], textarea[required]');
            let isValid = true;
            
            inputs.forEach(input => {
                if (!input.value.trim()) {
                    isValid = false;
                    input.style.borderColor = '#e74c3c';
                } else {
                    input.style.borderColor = '#e0e0e0';
                }
            });
            
            if (!isValid) {
                alert('Please fill all required fields.');
                return;
            }
            
            currentStep = step + 1;
            showStep(currentStep);
        }
        
        function prevStep(step) {
            currentStep = step - 1;
            showStep(currentStep);
        }
        
        // Filter courses based on selected college
        function filterCourses() {
            const collegeId = document.getElementById('selected_college').value;
            const courseArea = document.getElementById('course-selection-area');
            const firstChoice = document.getElementById('first_choice_course');
            const secondChoice = document.getElementById('second_choice_course');
            const thirdChoice = document.getElementById('third_choice_course');
            
            // Clear all course dropdowns
            firstChoice.innerHTML = '<option value="">Select first choice</option>';
            secondChoice.innerHTML = '<option value="">Select second choice (optional)</option>';
            thirdChoice.innerHTML = '<option value="">Select third choice (optional)</option>';
            
            if (collegeId && coursesData[collegeId]) {
                // Show course selection area
                courseArea.style.display = 'block';
                
                // Populate courses from selected college
                coursesData[collegeId].forEach(course => {
                    const option1 = new Option(course.course_code + ' - ' + course.course_name, course.id);
                    const option2 = new Option(course.course_code + ' - ' + course.course_name, course.id);
                    const option3 = new Option(course.course_code + ' - ' + course.course_name, course.id);
                    
                    firstChoice.add(option1);
                    secondChoice.add(option2);
                    thirdChoice.add(option3);
                });
                
                // Enable dropdowns
                firstChoice.disabled = false;
                secondChoice.disabled = false;
                thirdChoice.disabled = false;
            } else {
                // Hide course selection area if no college selected
                courseArea.style.display = 'none';
                firstChoice.disabled = true;
                secondChoice.disabled = true;
                thirdChoice.disabled = true;
            }
        }
        
        showStep(1);
        
        // Auto-copy address suggestion
        document.querySelector('textarea[name="current_address"]').addEventListener('blur', function() {
            const permanentAddr = document.querySelector('textarea[name="permanent_address"]');
            if (!permanentAddr.value && confirm('Use same address for permanent address?')) {
                permanentAddr.value = this.value;
            }
        });

        // Add this JavaScript function to handle strand-based college filtering
        function filterCollegesByStrand() {
            const strand = document.getElementById('senior_high_strand').value;
            const collegeSelect = document.getElementById('selected_college');
            const courseSelect = document.getElementById('first_choice_course');
            
            // Reset college and course selections
            collegeSelect.innerHTML = '<option value="">Select College</option>';
            courseSelect.innerHTML = '<option value="">Select Course</option>';
            
            if (!strand) return;
            
            // Get allowed colleges for this strand
            const allowedColleges = <?php echo json_encode(STRAND_COLLEGE_MAPPING); ?>[strand] || [];
            
            // Filter colleges based on strand
            <?php foreach ($colleges as $college): ?>
            if (allowedColleges.includes('<?php echo $college['college_code']; ?>')) {
                const option = new Option(
                    '<?php echo $college['college_code'] . ' - ' . $college['college_name']; ?>', 
                    '<?php echo $college['id']; ?>'
                );
                collegeSelect.add(option);
            }
            <?php endforeach; ?>
        }

        // Update the existing filterCourses function
        function filterCourses() {
            const collegeId = document.getElementById('selected_college').value;
            const strand = document.getElementById('senior_high_strand').value;
            const courseArea = document.getElementById('course-selection-area');
            const firstChoice = document.getElementById('first_choice_course');
            const secondChoice = document.getElementById('second_choice_course');
            const thirdChoice = document.getElementById('third_choice_course');
            
            // Clear all course dropdowns
            firstChoice.innerHTML = '<option value="">Select first choice</option>';
            secondChoice.innerHTML = '<option value="">Select second choice (optional)</option>';
            thirdChoice.innerHTML = '<option value="">Select third choice (optional)</option>';
            
            if (collegeId && coursesData[collegeId]) {
                courseArea.style.display = 'block';
                
                // Filter courses based on strand and college
                coursesData[collegeId].forEach(course => {
                    // Add logic here to filter courses based on strand if needed
                    const option1 = new Option(course.course_code + ' - ' + course.course_name, course.id);
                    const option2 = new Option(course.course_code + ' - ' + course.course_name, course.id);
                    const option3 = new Option(course.course_code + ' - ' + course.course_name, course.id);
                    
                    firstChoice.add(option1);
                    secondChoice.add(option2);
                    thirdChoice.add(option3);
                });
                
                firstChoice.disabled = false;
                secondChoice.disabled = false;
                thirdChoice.disabled = false;
            } else {
                courseArea.style.display = 'none';
                firstChoice.disabled = true;
                secondChoice.disabled = true;
                thirdChoice.disabled = true;
            }
        }
    </script>
</body>
</html>