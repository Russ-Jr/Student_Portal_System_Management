<?php
// Database Configuration for cPanel MySQL
define('DB_HOST', 'localhost');
define('DB_USER', 'ndasphilsinc');
define('DB_PASS', '%aa}gX)ig=Yh');
define('DB_NAME', 'ndasphilsinc_studentmngt_db');
define('DB_PORT', 3306);

// Application Configuration
define('SITE_URL', 'https://tito.ndasphilsinc.com/studentmngt/index.php'); // Your website URL
define('SITE_NAME', 'Student Management System');
define('SESSION_TIMEOUT', 3600); // 1 hour in seconds

// Security Configuration
define('PASSWORD_MIN_LENGTH', 8);
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_TIME', 900); // 15 minutes in seconds

// File Upload Configuration
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('MAX_FILE_SIZE', 5242880); // 5MB in bytes
define('ALLOWED_EXTENSIONS', ['jpg', 'jpeg', 'png', 'pdf']);

define('MAIL_HOST', 'mail.ndasphilsinc.com');
define('MAIL_USER', 'russel@ndasphilsinc.com');
define('MAIL_PASS', 'RusselNDAS2025');

// File: config.php

// ========== SHS Strand to College Department Mapping ==========
// Maps SHS Strand (Key) to an array of acceptable College Codes (Values)
// ========== SHS Strand to College Department Mapping (Updated per Database) ==========
// Maps SHS Strand (Key) to an array of acceptable College Codes (Values)

define('STRAND_COLLEGE_MAPPING', [

    // 1️⃣ STEM: Science, Technology, Engineering, Mathematics
    'STEM' => [
        'COE',    // College of Engineering
        'CS',     // College of Sciences (Biology, Chemistry, Physics, Math, etc.)
        'CCS',    // College of Computer Studies (IT, CS, IS, Data Science)
        'CASBE',  // College of Architecture and Sustainable Built Environment
        'CN',     // College of Nursing (Health Science Programs)
        'CPT'     // College of Physical Therapy (Health & Biomedical)
    ],

    // 2️⃣ ABM: Accountancy, Business & Management
    'ABM' => [
        'CBA',    // College of Business Administration
        'CA',     // College of Accountancy
        'CTHM',   // College of Tourism and Hospitality Management
        'CPA'     // College of Public Administration (for Management/Public Mgmt)
    ],

    // 3️⃣ HUMSS: Humanities & Social Sciences
    'HUMSS' => [
        'CHASS',  // College of Humanities, Arts & Social Sciences
        'CED',    // College of Education (Teaching Programs)
        'CL',     // College of Law (Legal Studies / Pre-Law)
        'CPA'     // College of Public Administration (Gov’t / Political Studies)
    ],

    // 4️⃣ GAS: General Academic Strand — open to most academic programs
    'GAS' => [
        'COE', 'CS', 'CCS', 'CASBE', 'CBA', 'CA', 'CHASS', 'CED', 'CN', 'CPT', 'CTHM', 'CPA', 'CL'
    ],

    // 5️⃣ ARTS & DESIGN
    'ARTS_DESIGN' => [
        'CHASS',  // Fine Arts, Multimedia, Music, Theatre, Communication Arts
        'CASBE',  // Architecture / Interior / Industrial Design
        'CCS'     // Multimedia Arts, Animation, Game Dev (Tech-based Creative Fields)
    ],

    // 6️⃣ SPORTS TRACK
    'SPORTS' => [
        'CPT',    // College of Physical Therapy (Sports Science / Sports Management)
        'COE'     // College of Engineering (PE, Human Kinetics, Exercise Tech-related)
    ],

    // 7️⃣ TVL: Technical-Vocational-Livelihood
    'TVL' => [
        'CCS',    // Information & Communication Technology (CS, IT, Web Dev)
        'COE',    // Industrial / Mechatronics / Electrical / Automotive Technology
        'CTHM',   // Hospitality / Culinary
        'CS',     // Agriculture, Fisheries, Marine Sciences
        'CN',     // Nursing, Midwifery, Allied Health
        'CBA'     // Entrepreneurship, Business Admin (Cosmetology / Business)
    ],

    // 8️⃣ CROSS-CUTTING PROGRAMS (open to multiple strands — for reference)
    'GENERAL' => [
        'CHASS',  // Criminology, Psychology, Communication, Media
        'CS',     // Forestry, Environmental Science, Marine Studies
        'CN',     // Nursing, Pharmacy, Radiologic Tech, Med Lab Science
        'CBA',    // Real Estate, Management
        'CCS',    // Library & Information Science, Game Development
        'CTHM'    // Tourism, Hospitality
    ]
]);


// Timezone Configuration
date_default_timezone_set('Asia/Manila'); // Set to Philippines timezone

// Error Reporting (set to 0 in production)
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Database Connection Class
class Database {
    private static $instance = null;
    private $connection;
    
    private function __construct() {
        try {
            $this->connection = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
            
            if ($this->connection->connect_error) {
                throw new Exception("Connection failed: " . $this->connection->connect_error);
            }
            
            $this->connection->set_charset("utf8mb4");
        } catch (Exception $e) {
            die("Database connection error: " . $e->getMessage());
        }
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new Database();
        }
        return self::$instance;
    }
    
    public function getConnection() {
        return $this->connection;
    }
    
    public function escape($value) {
        return $this->connection->real_escape_string($value);
    }
    
    public function query($sql) {
        return $this->connection->query($sql);
    }
    
    public function prepare($sql) {
        return $this->connection->prepare($sql);
    }
    
    public function getLastInsertId() {
        return $this->connection->insert_id;
    }
}

// Session Management
function startSecureSession() {
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.cookie_httponly', 1);
        ini_set('session.use_only_cookies', 1);
        ini_set('session.cookie_secure', 1); // Set to 1 if using HTTPS
        session_name('SMS_SESSION');
        session_start();
        
        // Session timeout check
        if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > SESSION_TIMEOUT)) {
            session_unset();
            session_destroy();
            header('Location: index.php?timeout=1');
            exit();
        }
        $_SESSION['last_activity'] = time();
        
        // Session regeneration for security
        if (!isset($_SESSION['created'])) {
            $_SESSION['created'] = time();
        } else if (time() - $_SESSION['created'] > 1800) {
            session_regenerate_id(true);
            $_SESSION['created'] = time();
        }
    }
}

// Check if user is logged in
function isLoggedIn() {
    return isset($_SESSION['user_id']) && isset($_SESSION['role']);
}

// Check user role
function hasRole($roles) {
    if (!isLoggedIn()) {
        return false;
    }
    
    if (!is_array($roles)) {
        $roles = [$roles];
    }
    
    return in_array($_SESSION['role'], $roles);
}

// Redirect if not logged in
function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: ../index.php');
        exit();
    }
}

// Redirect if doesn't have required role
function requireRole($roles) {
    requireLogin();
    if (!hasRole($roles)) {
        header('Location: ../unauthorized.php');
        exit();
    }
}

// Get current user info
function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }
    
    $db = Database::getInstance();
    $userId = $db->escape($_SESSION['user_id']);
    
    $query = "SELECT * FROM users WHERE id = '$userId' AND is_active = 1";
    $result = $db->query($query);
    
    if ($result && $result->num_rows > 0) {
        return $result->fetch_assoc();
    }
    
    return null;
}

// Audit logging function
function logAction($action, $tableName = null, $recordId = null, $oldValues = null, $newValues = null) {
    if (!isLoggedIn()) {
        return false;
    }
    
    $db = Database::getInstance();
    $userId = $db->escape($_SESSION['user_id']);
    $action = $db->escape($action);
    $tableName = $tableName ? "'" . $db->escape($tableName) . "'" : "NULL";
    $recordId = $recordId ? intval($recordId) : "NULL";
    $oldValues = $oldValues ? "'" . $db->escape(json_encode($oldValues)) . "'" : "NULL";
    $newValues = $newValues ? "'" . $db->escape(json_encode($newValues)) . "'" : "NULL";
    $ipAddress = $db->escape($_SERVER['REMOTE_ADDR']);
    
    $query = "INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address) 
              VALUES ('$userId', '$action', $tableName, $recordId, $oldValues, $newValues, '$ipAddress')";
    
    return $db->query($query);
}

// Sanitize input
function sanitize($data) {
    if (is_array($data)) {
        return array_map('sanitize', $data);
    }
    return htmlspecialchars(strip_tags(trim($data)), ENT_QUOTES, 'UTF-8');
}

// Format date for display
function formatDate($date, $format = 'F d, Y') {
    return date($format, strtotime($date));
}

// Calculate GPA
function calculateGPA($grades) {
    if (empty($grades)) {
        return 0;
    }
    
    $total = 0;
    $count = 0;
    
    foreach ($grades as $grade) {
        if ($grade['overall_grade'] !== null) {
            $total += $grade['overall_grade'];
            $count++;
        }
    }
    
    return $count > 0 ? round($total / $count, 2) : 0;
}

// Convert numeric grade to letter grade
function getLetterGrade($numericGrade) {
    if ($numericGrade >= 90) return 'A';
    if ($numericGrade >= 85) return 'B+';
    if ($numericGrade >= 80) return 'B';
    if ($numericGrade >= 75) return 'C+';
    if ($numericGrade >= 70) return 'C';
    if ($numericGrade >= 65) return 'D';
    return 'F';
}

// Generate secure random token
function generateToken($length = 32) {
    return bin2hex(random_bytes($length));
}

// Validate email
function isValidEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

// Validate password strength
function isValidPassword($password) {
    return strlen($password) >= PASSWORD_MIN_LENGTH &&
           preg_match('/[A-Z]/', $password) &&
           preg_match('/[a-z]/', $password) &&
           preg_match('/[0-9]/', $password);
}

// Get current active school year
function getCurrentSchoolYear($conn) {
    $query = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
    $result = $conn->query($query);
    
    if ($result && $result->num_rows > 0) {
        return $result->fetch_assoc();
    }
    
    // If no active school year, return null
    return null;
}

// Alternative: Use with Database class
function getActiveSchoolYear() {
    $db = Database::getInstance();
    $query = "SELECT * FROM school_years WHERE is_active = 1 ORDER BY start_date DESC LIMIT 1";
    $result = $db->query($query);
    
    if ($result && $result->num_rows > 0) {
        return $result->fetch_assoc();
    }
    
    return null;
}

// Helper function for audit logging with connection parameter
function logAudit($conn, $userId, $action, $tableName = null, $recordId = null, $oldValues = null, $newValues = null) {
    $userId = $conn->real_escape_string($userId);
    $action = $conn->real_escape_string($action);
    $tableName = $tableName ? "'" . $conn->real_escape_string($tableName) . "'" : "NULL";
    $recordId = $recordId ? intval($recordId) : "NULL";
    $oldValues = $oldValues ? "'" . $conn->real_escape_string($oldValues) . "'" : "NULL";
    $newValues = $newValues ? "'" . $conn->real_escape_string($newValues) . "'" : "NULL";
    $ipAddress = $conn->real_escape_string($_SERVER['REMOTE_ADDR']);
    
    $query = "INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address) 
              VALUES ('$userId', '$action', $tableName, $recordId, $oldValues, $newValues, '$ipAddress')";
    
    return $conn->query($query);
}
?>
