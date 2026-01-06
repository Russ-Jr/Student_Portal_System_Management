<?php
require_once '../config.php';
startSecureSession();
requireRole(['student']);

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';

// ✅ CRITICAL VALIDATION: Verify student has student number
if (empty($user['student_number'])) {
    echo '<script>alert("Invalid student account. Please contact the registrar."); window.location.href="../logout.php";</script>';
    exit();
}

// Handle password change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $currentPassword = $_POST['current_password'];
    $newPassword = $_POST['new_password'];
    $confirmPassword = $_POST['confirm_password'];

    // Fetch user from DB to verify current password
    $userQuery = "SELECT password FROM users WHERE id = '" . $user['id'] . "'";
    $userResult = $db->query($userQuery);
    $userData = $userResult->fetch_assoc();

    if (password_verify($currentPassword, $userData['password'])) {
        if ($newPassword === $confirmPassword) {
            if (strlen($newPassword) >= 8) {
                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                $updateQuery = "UPDATE users SET password = '" . $db->escape($hashedPassword) . "' WHERE id = '" . $user['id'] . "'";
                
                if ($db->query($updateQuery)) {
                    $message = "Password successfully updated.";
                    $messageType = "success";
                    logAudit($db->getConnection(), $user['id'], 'Password Change', 'users', $user['id'], null, 'New password set.');
                } else {
                    $message = "Error updating password: " . $db->getConnection()->error;
                    $messageType = "error";
                }
            } else {
                $message = "New password must be at least 8 characters long.";
                $messageType = "error";
            }
        } else {
            $message = "New password and confirmation password do not match.";
            $messageType = "error";
        }
    } else {
        $message = "Incorrect current password.";
        $messageType = "error";
    }
}

// Handle profile update (Personal Information)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    // Sanitize and validate inputs
    $firstName = trim($_POST['first_name']);
    $lastName = trim($_POST['last_name']);
    $contactNumber = trim($_POST['contact_number']);
    $address = trim($_POST['address']);
    $dateOfBirth = trim($_POST['date_of_birth']);
    $gender = trim($_POST['gender']);
    $civilStatus = trim($_POST['civil_status']);
    $email = trim($_POST['email']);
    
    // Simple validation
    if (empty($firstName) || empty($lastName) || empty($email) || empty($contactNumber)) {
        $message = "First Name, Last Name, Email, and Contact Number are required fields.";
        $messageType = "error";
    } else if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = "Invalid email format.";
        $messageType = "error";
    } else {
        // Build the update query
        $updateQuery = "
            UPDATE users SET
                first_name = ?,
                last_name = ?,
                contact_number = ?,
                address = ?,
                date_of_birth = ?,
                gender = ?,
                civil_status = ?,
                email = ?
            WHERE id = ?
        ";
        
        $stmt = $db->getConnection()->prepare($updateQuery);
        $stmt->bind_param("ssssssssi", 
            $firstName, $lastName, $contactNumber, $address, $dateOfBirth, 
            $gender, $civilStatus, $email, $user['id']
        );
        
        if ($stmt->execute()) {
            $message = "Your profile information has been successfully updated.";
            $messageType = "success";
            // Update the session user data immediately
            $_SESSION['user']['first_name'] = $firstName;
            $_SESSION['user']['last_name'] = $lastName;
            // Re-fetch user to update $user variable
            $user = getCurrentUser();
            logAudit($db->getConnection(), $user['id'], 'Student Profile Update', 'users', $user['id']);
        } else {
            $message = "Error updating profile: " . $stmt->error;
            $messageType = "error";
        }
        $stmt->close();
    }
}


// Fetch detailed student information
$studentDetailsQuery = "
    SELECT 
        u.*,
        c.course_name,
        c.course_code,
        col.college_name,
        sas.gpa,
        sas.academic_status
    FROM users u
    LEFT JOIN courses c ON u.course_id = c.id
    LEFT JOIN colleges col ON u.college_id = col.id
    LEFT JOIN student_academic_status sas ON u.id = sas.student_id
    WHERE u.id = ?
    ORDER BY sas.id DESC
    LIMIT 1
";
$stmt = $db->getConnection()->prepare($studentDetailsQuery);
$stmt->bind_param("i", $user['id']);
$stmt->execute();
$studentDetails = $stmt->get_result()->fetch_assoc();

if (!$studentDetails) {
    // If details fetch failed, use minimal user data
    $studentDetails = $user;
    $studentDetails['course_name'] = 'N/A';
    $studentDetails['college_name'] = 'N/A';
    $studentDetails['gpa'] = 'N/A';
    $studentDetails['academic_status'] = 'Active';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - Student Portal</title>
    <style>
        /* Minimalist Style Definitions matching Dashboard */
        :root {
            --primary: #27ae60; /* Success/Green */
            --primary-dark: #219150;
            --text-dark: #2c3e50;
            --text-light: #7f8c8d;
            --bg-light: #f9fbfd;
            --white: #ffffff;
            --border: #eaedf0;
            --danger: #e74c3c;
            --danger-light: #fef0f0;
            --sidebar-width: 250px;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { 
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; 
            background-color: var(--bg-light); 
            color: var(--text-dark);
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* Minimal Navbar */
        .navbar { 
            background: var(--white); 
            height: 60px;
            padding: 0 40px; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            border-bottom: 1px solid var(--border);
            position: fixed;
            top: 0;
            width: 100%;
            z-index: 1000;
        }
        .navbar-brand { font-size: 18px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 10px; }
        .navbar-brand img { height: 35px; }
        .user-menu { font-size: 14px; color: var(--text-light); display: flex; gap: 20px; align-items: center; }
        .logout-link { color: var(--danger); text-decoration: none; font-weight: 500; }
        .nav-link { color: var(--text-dark); text-decoration: none; font-weight: 500; transition: color 0.2s; }
        .nav-link:hover { color: var(--primary); }

        /* Sidebar & Overlay Logic */
        .sidebar-container {
            position: fixed;
            left: 0;
            top: 60px;
            bottom: 0;
            width: 15px;
            z-index: 2000;
            transition: width 0.3s ease;
        }
        .sidebar-content {
            background: var(--text-dark);
            height: 100%;
            width: var(--sidebar-width);
            position: absolute;
            left: calc(0px - var(--sidebar-width));
            transition: left 0.3s ease;
            padding: 20px 0;
            overflow-y: auto;
            box-shadow: 5px 0 15px rgba(0,0,0,0.1);
        }
        .sidebar-header {
            color: #bdc3c7;
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: 1px;
            padding: 10px 25px;
            margin-bottom: 10px;
            border-bottom: 1px solid rgba(255,255,255,0.1);
        }
        .sidebar-container:hover { width: var(--sidebar-width); }
        .sidebar-container:hover .sidebar-content { left: 0; }
        
        .body-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.6);
            z-index: 1500;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.3s ease;
        }
        .sidebar-container:hover ~ .body-overlay { opacity: 1; pointer-events: auto; }

        .side-link {
            display: flex;
            align-items: center;
            padding: 12px 25px;
            color: #ecf0f1;
            text-decoration: none;
            font-size: 14px;
            transition: background 0.2s;
            border-left: 3px solid transparent;
        }
        .side-link:hover {
            background: rgba(255,255,255,0.05);
            border-left-color: var(--primary);
        }
        .side-icon { width: 25px; margin-right: 10px; text-align: center; }
        
        .sidebar-trigger-cue {
            position: absolute;
            left: 0;
            top: 50%;
            transform: translateY(-50%);
            width: 4px;
            height: 40px;
            background: var(--primary);
            border-radius: 0 4px 4px 0;
            opacity: 0.6;
        }

        /* Main Wrapper (Matches Dashboard) */
        .main-wrapper { 
            margin-top: 60px;
            padding: 40px;
            max-width: 1400px;
            margin-left: auto;
            margin-right: auto;
        }

        /* Page Header */
        .page-header { 
            text-align: center;
            margin-bottom: 40px;
        }
        .page-title { 
            font-size: 28px; 
            font-weight: 300; 
            color: var(--text-dark); 
            margin-bottom: 5px; 
        }
        .page-subtitle { 
            color: var(--text-light); 
            font-size: 13px;
            display: inline-block;
            background: white;
            padding: 5px 15px;
            border-radius: 20px;
            border: 1px solid var(--border);
        }

        /* Responsive Grid Layout */
        .profile-grid {
            display: grid;
            grid-template-columns: 2fr 1fr; /* 2 parts main, 1 part sidebar */
            gap: 30px;
            align-items: start; /* Prevents cards from stretching vertically */
        }
        
        /* Grid Column Contraints */
        .profile-grid > div {
            min-width: 0; /* Prevents grid blowout on overflow */
        }
        
        /* General Section Card */
        .section-card { 
            background: var(--white); 
            border: 1px solid var(--border);
            border-radius: 8px; 
            margin-bottom: 25px; 
            overflow: hidden;
            width: 100%;
        }
        .card-header { 
            padding: 15px 25px; 
            border-bottom: 1px solid var(--border); 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
        }
        .card-title { 
            font-size: 16px; 
            color: var(--text-dark); 
            font-weight: 600; 
        }
        .card-body { 
            padding: 25px; 
        }

        /* Form Styling */
        .form-group {
            margin-bottom: 15px;
            display: flex;
            flex-direction: column;
        }
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }
        .form-group label {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-light);
            margin-bottom: 5px;
            text-transform: uppercase;
        }
        .form-group input, 
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 4px;
            font-size: 14px;
            color: var(--text-dark);
            transition: border-color 0.2s;
            background-color: var(--bg-light);
            box-sizing: border-box;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            outline: none;
            border-color: var(--primary);
            background-color: var(--white);
        }
        
        /* Read-only fields */
        .read-only-field {
            background-color: #f0f3f6;
            padding: 10px 12px;
            border-radius: 4px;
            font-size: 14px;
            color: var(--text-dark);
            font-weight: 500;
            border: 1px solid transparent; 
        }

        /* Buttons */
        .btn { 
            padding: 10px 20px; 
            border-radius: 4px; 
            border: none; 
            font-size: 13px; 
            font-weight: 600; 
            cursor: pointer; 
            text-decoration: none; 
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            transition: all 0.2s; 
            width: 100%; /* Make buttons full width in sidebar */
            box-sizing: border-box;
        }
        .btn-primary { 
            background-color: var(--primary); 
            color: white; 
        }
        .btn-primary:hover { 
            background-color: var(--primary-dark); 
        }
        .btn-secondary { 
            background-color: var(--text-dark); 
            color: white;
        }
        .btn-secondary:hover {
            background-color: var(--text-light);
        }

        /* Alerts */
        .alert { 
            padding: 15px 20px; 
            border-radius: 6px; 
            margin-bottom: 25px; 
            font-size: 14px; 
            display: flex; 
            align-items: center; 
            gap: 10px; 
        }
        .alert-success { background: #e6f7ef; border: 1px solid var(--primary); color: var(--primary-dark); }
        .alert-error { background: var(--danger-light); border: 1px solid var(--danger); color: var(--danger); }
        
        /* Academic Status Card */
        .academic-status-card {
            background: #f4f8fb;
            border-left: 4px solid #3498db;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 20px;
        }
        .status-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 0;
            border-bottom: 1px dotted #e1e8ed;
            font-size: 13px;
        }
        .status-item:last-child { border-bottom: none; }
        .status-label { font-weight: 600; color: var(--text-dark); }
        .status-value { font-weight: 500; color: var(--text-light); text-align: right; }
        .status-gpa { font-size: 24px; font-weight: 700; color: var(--text-dark); }
        .status-gpa-label { font-size: 11px; text-transform: uppercase; color: var(--text-light); }
        .gpa-container {
            text-align: center;
            padding: 15px 0 5px 0;
            margin-top: 10px;
            border-top: 1px solid var(--border);
        }

        /* Responsive adjustments */
        @media (max-width: 1024px) {
            .main-wrapper { padding: 20px; }
            .navbar { padding: 0 20px; }
            /* Stack columns on tablet/mobile so sidebar doesn't get too thin */
            .profile-grid {
                grid-template-columns: 1fr;
            }
            .form-row {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            <img src="../images/NDAS-short-logo.png" alt="Logo">
            Student Portal
        </div>
        <div class="user-menu">
            <span><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></span>
            <a href="../logout.php" class="logout-link">Sign Out</a>
        </div>
    </nav>

    <div class="sidebar-container">
        <div class="sidebar-trigger-cue"></div>
        <div class="sidebar-content">
            <div class="sidebar-header">Quick Actions</div>
            
            <a href="enroll.php" class="side-link">
                <span class="side-icon">📝</span> Enroll Subjects
            </a>
            <a href="enrollment_status.php" class="side-link">
                <span class="side-icon">📚</span> My Schedule
            </a>
            <a href="curriculum_checklist.php" class="side-link">
                <span class="side-icon">📋</span> Curriculum
            </a>
            <a href="print_cor.php" class="side-link">
                <span class="side-icon">🖨️</span> Print COR
            </a>
            <a href="profile.php" class="side-link">
                <span class="side-icon">👤</span> My Profile
            </a>
            <a href="dashboard.php" class="side-link">
                <span class="side-icon">🏠</span> Dashboard
            </a>
        </div>
    </div>

    <div class="body-overlay"></div>

    <div class="main-wrapper">
        
        <div class="page-header">
            <h1 class="page-title">My Profile</h1>
            <div class="page-subtitle">
                Student Number: <strong><?php echo htmlspecialchars($studentDetails['student_number']); ?></strong>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType === 'success' ? 'success' : 'error'; ?>">
                <span><?php echo $messageType === 'success' ? '✅' : '❌'; ?></span>
                <span><?php echo htmlspecialchars($message); ?></span>
            </div>
        <?php endif; ?>

        <div class="profile-grid">
            <div>
                <div class="section-card">
                    <div class="card-header">
                        <h2 class="card-title">📝 Personal Details</h2>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="">
                            <div class="form-row">
                                <div class="form-group">
                                    <label for="last_name">Last Name</label>
                                    <input type="text" id="last_name" name="last_name" 
                                           value="<?php echo htmlspecialchars($studentDetails['last_name']); ?>" required>
                                </div>
                                <div class="form-group">
                                    <label for="first_name">First Name</label>
                                    <input type="text" id="first_name" name="first_name" 
                                           value="<?php echo htmlspecialchars($studentDetails['first_name']); ?>" required>
                                </div>
                            </div>
                            
                            <div class="form-row">
                                <div class="form-group">
                                    <label for="email">Personal Email</label>
                                    <input type="email" id="email" name="email" 
                                           value="<?php echo htmlspecialchars($studentDetails['email']); ?>" required>
                                </div>
                                <div class="form-group">
                                    <label for="contact_number">Contact Number</label>
                                    <input type="text" id="contact_number" name="contact_number" 
                                           value="<?php echo htmlspecialchars($studentDetails['contact_number']); ?>" required>
                                </div>
                            </div>

                            <div class="form-row">
                                <div class="form-group">
                                    <label for="date_of_birth">Date of Birth</label>
                                    <input type="date" id="date_of_birth" name="date_of_birth" 
                                           value="<?php echo htmlspecialchars($studentDetails['date_of_birth']); ?>">
                                </div>
                                <div class="form-group">
                                    <label for="gender">Gender</label>
                                    <select id="gender" name="gender">
                                        <option value="">Select Gender</option>
                                        <option value="Male" <?php echo $studentDetails['gender'] === 'Male' ? 'selected' : ''; ?>>Male</option>
                                        <option value="Female" <?php echo $studentDetails['gender'] === 'Female' ? 'selected' : ''; ?>>Female</option>
                                        <option value="Other" <?php echo $studentDetails['gender'] === 'Other' ? 'selected' : ''; ?>>Other</option>
                                    </select>
                                </div>
                            </div>
                            
                            <div class="form-row">
                                <div class="form-group">
                                    <label for="civil_status">Civil Status</label>
                                    <select id="civil_status" name="civil_status">
                                        <option value="">Select Status</option>
                                        <option value="Single" <?php echo $studentDetails['civil_status'] === 'Single' ? 'selected' : ''; ?>>Single</option>
                                        <option value="Married" <?php echo $studentDetails['civil_status'] === 'Married' ? 'selected' : ''; ?>>Married</option>
                                        <option value="Divorced" <?php echo $studentDetails['civil_status'] === 'Divorced' ? 'selected' : ''; ?>>Divorced</option>
                                        <option value="Widowed" <?php echo $studentDetails['civil_status'] === 'Widowed' ? 'selected' : ''; ?>>Widowed</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="school_email">School Email (Read Only)</label>
                                    <div class="read-only-field">
                                        <?php echo htmlspecialchars($studentDetails['school_email'] ?? 'N/A'); ?>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="form-group">
                                <label for="address">Permanent Address</label>
                                <textarea id="address" name="address" rows="2"><?php echo htmlspecialchars($studentDetails['address']); ?></textarea>
                            </div>
                            
                            <button type="submit" name="update_profile" class="btn btn-primary" style="margin-top: 10px;">
                                Save Personal Details
                            </button>
                        </form>
                    </div>
                </div>

                <div class="section-card">
                    <div class="card-header">
                        <h2 class="card-title">🎓 Academic Information</h2>
                        <a href="curriculum_checklist.php" style="font-size:12px; color:var(--primary); text-decoration:none; font-weight:600;">View Checklist</a>
                    </div>
                    <div class="card-body">
                        <div class="academic-status-card">
                            <div class="status-item">
                                <span class="status-label">College</span>
                                <span class="status-value"><?php echo htmlspecialchars($studentDetails['college_name'] ?? 'N/A'); ?></span>
                            </div>
                            <div class="status-item">
                                <span class="status-label">Program</span>
                                <span class="status-value">
                                    <?php echo htmlspecialchars($studentDetails['course_code'] ?? 'N/A'); ?>
                                </span>
                            </div>
                            <div class="status-item">
                                <span class="status-label">Year Level / Section</span>
                                <span class="status-value">
                                    Year <?php echo htmlspecialchars($studentDetails['year_level']); ?>
                                    / <?php echo htmlspecialchars($studentDetails['course_section'] ?? 'N/A'); ?>
                                </span>
                            </div>
                            <div class="status-item">
                                <span class="status-label">Academic Status</span>
                                <span class="status-value" style="color: <?php echo $studentDetails['academic_status'] === 'Probation' ? '#f39c12' : '#2ecc71'; ?>; font-weight:700;">
                                    <?php echo htmlspecialchars(ucfirst($studentDetails['academic_status'] ?? 'Active')); ?>
                                </span>
                            </div>
                            
                            <?php if ($studentDetails['gpa'] !== 'N/A' && $studentDetails['gpa'] !== null): ?>
                            <div class="gpa-container">
                                <div class="status-gpa-label">General Weighted Average</div>
                                <div class="status-gpa">
                                    <?php echo number_format($studentDetails['gpa'], 2); ?>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="sidebar-area">
                
                <div class="section-card">
                    <div class="card-header">
                        <h2 class="card-title">🔒 Account Security</h2>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="">
                            <div class="form-group">
                                <label for="current_password">Current Password</label>
                                <input type="password" id="current_password" name="current_password" required>
                            </div>
                            <div class="form-group">
                                <label for="new_password">New Password</label>
                                <input type="password" id="new_password" name="new_password" required minlength="8" placeholder="Min 8 chars">
                            </div>
                            <div class="form-group">
                                <label for="confirm_password">Confirm New Password</label>
                                <input type="password" id="confirm_password" name="confirm_password" required minlength="8">
                            </div>
                            
                            <button type="submit" name="change_password" class="btn btn-secondary" style="margin-top: 10px;">
                                Update Password
                            </button>
                        </form>
                    </div>
                </div>
                
                <div class="section-card">
                    <div class="card-header">
                        <h2 class="card-title">⚡ Shortcuts</h2>
                    </div>
                    <div class="card-body" style="display: flex; flex-direction: column; gap: 10px;">
                        <a href="enroll.php" class="btn btn-primary" style="text-align:center;">
                            📝 Enroll Subjects
                        </a>
                        <a href="enrollment_status.php" class="btn btn-secondary" style="text-align:center;">
                            📚 My Schedule
                        </a>
                        <a href="print_cor.php" class="btn btn-secondary" style="text-align:center;">
                            🖨️ Print COR
                        </a>
                    </div>
                </div>
                
            </div>
        </div>
    </div>
    
</body>
</html>