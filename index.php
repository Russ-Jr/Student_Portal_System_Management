<?php
require_once 'config.php';
startSecureSession();

// --- Configuration for Emergency Login Bypass ---
// IMPORTANT: Remove after successful login
const EMERGENCY_ADMIN_USER = 'ADMIN001';
const EMERGENCY_ADMIN_PASS = 'Admin@123';
// --- End of Emergency Configuration ---

// Redirect if already logged in
if (isLoggedIn()) {
    $role = $_SESSION['role'];
    header("Location: $role/dashboard.php");
    exit();
}

$error = '';
$success = '';

if (isset($_GET['timeout'])) {
    $error = 'Your session has expired. Please login again.';
}

if (isset($_GET['logout'])) {
    $success = 'You have been successfully logged out.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId = sanitize($_POST['user_id'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (empty($userId) || empty($password)) {
        $error = 'Please enter both User ID and Password.';
    } else {
        // ----------------------------------------------------------------------
        // EMERGENCY OVERRIDE CHECK (TEMPORARY FIX)
        // ----------------------------------------------------------------------
        if ($userId === EMERGENCY_ADMIN_USER && $password === EMERGENCY_ADMIN_PASS) {
            $db = Database::getInstance();
            $safeUserId = $db->escape(EMERGENCY_ADMIN_USER);
            $query = "SELECT * FROM users WHERE user_id = '$safeUserId' AND is_active = 1";
            $result = $db->query($query);
            
            if ($result && $result->num_rows > 0) {
                $user = $result->fetch_assoc();
                
                // Successful emergency login
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user_code'] = $user['user_id'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['first_name'] = $user['first_name'];
                $_SESSION['last_name'] = $user['last_name'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['college_id'] = $user['college_id'];
                $_SESSION['department_id'] = $user['department_id'];
                $_SESSION['last_activity'] = time();
                $_SESSION['created'] = time();
                
                logAction('User Login (Emergency Override)', 'users', $user['id']);
                
                $redirectUrl = $user['role'] . '/dashboard.php';
                header("Location: $redirectUrl");
                exit();
            }
        } 
        // ----------------------------------------------------------------------
        // END EMERGENCY OVERRIDE CHECK
        // ----------------------------------------------------------------------

        // STANDARD LOGIN LOGIC
        $db = Database::getInstance();
        
        // ✅ NEW: FLEXIBLE STUDENT NUMBER FORMAT HANDLING
        // Accept both "2025-00001" and "202500001" formats
        $processedUserId = $userId;
        
        // Check if input looks like a student number without dash (9 digits)
        if (preg_match('/^\d{9}$/', $userId)) {
            // Format: 202500001 -> 2025-00001
            $processedUserId = substr($userId, 0, 4) . '-' . substr($userId, 4);
        }
        
        $safeUserId = $db->escape($processedUserId);
        
        // Query to find user by user_id, email, OR student_number (with flexible format)
        $query = "SELECT * FROM users 
                  WHERE (user_id = '$safeUserId' 
                         OR email = '$safeUserId' 
                         OR student_number = '$safeUserId')
                  AND is_active = 1";
        
        $result = $db->query($query);
        
        if ($result && $result->num_rows > 0) {
            $user = $result->fetch_assoc();
            
            if (password_verify($password, $user['password'])) {
                // Successful login
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user_code'] = $user['user_id'];
                $_SESSION['student_number'] = $user['student_number']; // ✅ NEW: Store student number
                $_SESSION['email'] = $user['email'];
                $_SESSION['school_email'] = $user['school_email']; // ✅ NEW: Store school email
                $_SESSION['first_name'] = $user['first_name'];
                $_SESSION['last_name'] = $user['last_name'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['college_id'] = $user['college_id'];
                $_SESSION['department_id'] = $user['department_id'];
                $_SESSION['course_id'] = $user['course_id']; // ✅ NEW: Store course
                $_SESSION['year_level'] = $user['year_level'];
                $_SESSION['semester'] = $user['semester'];
                $_SESSION['last_activity'] = time();
                $_SESSION['created'] = time();
                
                logAction('User Login', 'users', $user['id']);
                
                // Role-based redirection
                switch ($user['role']) {
                    case 'student':
                        $redirectUrl = 'student/dashboard.php';
                        break;
                    case 'teacher':
                    case 'professor':
                        $redirectUrl = 'teacher/dashboard.php';
                        break;
                    case 'chairperson':
                        $redirectUrl = 'chairperson/dashboard.php';
                        break;
                    case 'dean':
                        $redirectUrl = 'dean/dashboard.php';
                        break;
                    case 'registrar':
                        $redirectUrl = 'registrar/dashboard.php';
                        break;
                    case 'admin':
                        $redirectUrl = 'admin/dashboard.php';
                        break;
                    case 'admission_officer':
                        $redirectUrl = 'admission/dashboard.php';
                        break;
                    default:
                        $redirectUrl = 'student/dashboard.php';
                }
                
                header("Location: $redirectUrl");
                exit();
            } else {
                $error = 'Invalid User ID or Password.';
                logAction('Failed Login Attempt - Wrong Password', 'users', null, null, ['attempted_user' => $userId]);
            }
        } else {
            $error = 'Invalid User ID or Password.';
            logAction('Failed Login Attempt - User Not Found', 'users', null, null, ['attempted_user' => $userId]);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - <?php echo SITE_NAME; ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            /* FIXED: Ensure URL is quoted and using a robust path */
            background: url('images/Tower.jpg') no-repeat center center fixed;
            background-size: cover; /* Added for better responsiveness */
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            position: relative; /* Needed for the overlay to be positioned correctly */
        }
        
        /* NEW: Black Opacity Overlay */
        body::before {
            content: '';
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.6); /* Black color with 40% opacity */
            z-index: -1; /* Place it behind the login container */
        }
        
        .login-container {
            background: white;
            border-radius: 10px;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.2);
            overflow: hidden;
            max-width: 450px;
            width: 100%;
        }
        
        .login-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 30px;
            text-align: center;
        }
        
        .login-header h1 {
            font-size: 24px;
            margin-bottom: 5px;
        }
        
        .login-header p {
            font-size: 14px;
            opacity: 0.9;
        }
        
        .login-body {
            padding: 30px;
        }
        
        .form-group {
            margin-bottom: 20px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 8px;
            color: #333;
            font-weight: 500;
            font-size: 14px;
        }
        
        .form-group input {
            width: 100%;
            padding: 12px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-size: 14px;
            transition: border-color 0.3s;
        }
        
        .form-group input:focus {
            outline: none;
            border-color: #667eea;
        }
        
        .form-hint {
            font-size: 12px;
            color: #999;
            margin-top: 5px;
        }
        
        .alert {
            padding: 12px;
            border-radius: 5px;
            margin-bottom: 20px;
            font-size: 14px;
        }
        
        .alert-error {
            background-color: #fee;
            color: #c33;
            border: 1px solid #fcc;
        }
        
        .alert-success {
            background-color: #efe;
            color: #3c3;
            border: 1px solid #cfc;
        }
        
        .btn {
            width: 100%;
            padding: 12px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 5px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        
        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
        }
        
        .btn:active {
            transform: translateY(0);
        }
        
        .login-footer {
            text-align: center;
            padding: 20px;
            background-color: #f8f9fa;
            font-size: 12px;
            color: #666;
        }
        
        .info-box {
            background-color: #e7f3ff;
            border-left: 4px solid #2196F3;
            padding: 15px;
            margin-top: 20px;
            font-size: 13px;
            color: #555;
            border-radius: 5px;
        }
        
        .info-box strong {
            color: #2196F3;
            display: block;
            margin-bottom: 8px;
        }
        
        .info-box ul {
            margin-left: 20px;
            margin-top: 5px;
        }
        
        .info-box li {
            margin-bottom: 3px;
        }
    </style>
</head>
<body>
    <div class="login-container">
        <div class="login-header">
            <h1><?php echo SITE_NAME; ?></h1>
            <p>Secure Access Portal</p>
        </div>
        
        <div class="login-body">
            <?php if ($error): ?>
                <div class="alert alert-error"><?php echo $error; ?></div>
            <?php endif; ?>
            
            <?php if ($success): ?>
                <div class="alert alert-success"><?php echo $success; ?></div>
            <?php endif; ?>
            
            <form method="POST" action="index.php">
                <div class="form-group">
                    <label for="user_id">User ID / Student Number / Email</label>
                    <input type="text" id="user_id" name="user_id" required 
                           placeholder="Enter your credentials" 
                           value="<?php echo isset($_POST['user_id']) ? htmlspecialchars($_POST['user_id']) : ''; ?>">
                    <div class="form-hint">
                        Students: You can enter your student number with or without the dash<br>
                        (e.g., 2025-00001 or 202500001)
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" required 
                           placeholder="Enter your password">
                </div>
                
                <button type="submit" class="btn">Login</button>
            </form>
            
            <div class="info-box">
                <strong>📌 Login Information:</strong>
                <ul>
                    <li><strong>Students:</strong> Use your Student Number (with or without dash)</li>
                    <li><strong>Faculty/Staff:</strong> Use your User ID or Email</li>
                    <li><strong>First-time users:</strong> Check your email for login credentials</li>
                </ul>
            </div>
        </div>
        
        <div class="login-footer">
            &copy; <?php echo date('Y'); ?> <?php echo SITE_NAME; ?>. All rights reserved.
        </div>
    </div>
</body>
</html>