<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean', 'admin']);

$db = Database::getInstance();
$conn = $db->getConnection();
$user = getCurrentUser();

$message = '';
$messageType = '';

// ========== GET DEAN'S COLLEGE ID ==========
$deanCollegeId = $user['college_id'] ?? 0;

// Handle application status change with PREPARED STATEMENTS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_status'])) {
    $applicationId = intval($_POST['application_id']);
    $newStatus = sanitize($_POST['new_status']);
    $remarks = sanitize($_POST['remarks']);
    $declineReason = sanitize($_POST['decline_reason']);
    $assignedCourseId = !empty($_POST['assigned_course_id']) ? intval($_POST['assigned_course_id']) : null;
    
    // ========== VERIFY APPLICATION BELONGS TO DEAN'S COLLEGE (via selected_college_id) ==========
    $verifyStmt = $conn->prepare("SELECT sa.id FROM student_applications sa
                                   WHERE sa.id = ? AND sa.selected_college_id = ?");
    $verifyStmt->bind_param("ii", $applicationId, $deanCollegeId);
    $verifyStmt->execute();
    $verifyResult = $verifyStmt->get_result();
    
    if ($verifyResult->num_rows === 0) {
        $message = 'Unauthorized: You can only modify applications for your college.';
        $messageType = 'error';
    } else {
        // Get the course's department_id
        $assignedDeptId = null;
        if ($assignedCourseId) {
            $deptStmt = $conn->prepare("SELECT c.id as course_id, d.id as dept_id 
                                         FROM courses c
                                         LEFT JOIN departments d ON c.college_id = d.college_id
                                         WHERE c.id = ?
                                         LIMIT 1");
            $deptStmt->bind_param("i", $assignedCourseId);
            $deptStmt->execute();
            $deptResult = $deptStmt->get_result();
            if ($deptRow = $deptResult->fetch_assoc()) {
                $assignedDeptId = $deptRow['dept_id'];
            }
            $deptStmt->close();
        }
        
        // Update with prepared statement
        $updateStmt = $conn->prepare("UPDATE student_applications SET 
            application_status = ?,
            remarks = ?,
            decline_reason = ?,
            assigned_course_id = ?,
            assigned_college_id = ?,
            assigned_department_id = ?,
            reviewed_by = ?,
            reviewed_at = NOW()
            WHERE id = ?");
        
        $updateStmt->bind_param("sssiiiii", $newStatus, $remarks, $declineReason, 
                                $assignedCourseId, $deanCollegeId, $assignedDeptId, $user['id'], $applicationId);
        
        if ($updateStmt->execute()) {
            $message = 'Application status updated successfully!';
            $messageType = 'success';
            
            logAction('Updated Application Status', 'student_applications', $applicationId, null, [
                'new_status' => $newStatus
            ]);
        } else {
            $message = 'Error updating application status.';
            $messageType = 'error';
        }
        $updateStmt->close();
    }
    $verifyStmt->close();
}

// Get filters
$statusFilter = isset($_GET['status']) ? sanitize($_GET['status']) : '';
$courseFilter = isset($_GET['course']) ? intval($_GET['course']) : 0;
$searchQuery = isset($_GET['search']) ? sanitize($_GET['search']) : '';
$viewId = isset($_GET['view']) ? intval($_GET['view']) : 0;

// ========== BUILD SECURE QUERY WITH SELECTED_COLLEGE_ID FILTER ==========
$params = [];
$types = "";
$baseWhere = "WHERE sa.selected_college_id = ?";
$params[] = $deanCollegeId;
$types .= "i";

if ($statusFilter && in_array($statusFilter, ['pending', 'under_review', 'approved', 'declined', 'enrolled'])) {
    $baseWhere .= " AND sa.application_status = ?";
    $params[] = $statusFilter;
    $types .= "s";
}
if ($courseFilter > 0) {
    $baseWhere .= " AND sa.first_choice_course_id = ?";
    $params[] = $courseFilter;
    $types .= "i";
}
if ($searchQuery) {
    $baseWhere .= " AND (sa.application_number LIKE ? OR sa.first_name LIKE ? OR sa.last_name LIKE ? OR sa.email LIKE ?)";
    $searchLike = "%$searchQuery%";
    $params[] = $searchLike;
    $params[] = $searchLike;
    $params[] = $searchLike;
    $params[] = $searchLike;
    $types .= "ssss";
}

// Get applications with prepared statement
$applicationsQuery = "SELECT sa.*, 
    c1.course_name as first_choice_name, c1.course_code as first_choice_code,
    c2.course_name as second_choice_name, c2.course_code as second_choice_code,
    c3.course_name as third_choice_name, c3.course_code as third_choice_code,
    selected_col.college_name as selected_college_name,
    col1.college_name as first_college_name,
    CONCAT(reviewer.first_name, ' ', reviewer.last_name) as reviewer_name
    FROM student_applications sa
    LEFT JOIN colleges selected_col ON sa.selected_college_id = selected_col.id
    INNER JOIN courses c1 ON sa.first_choice_course_id = c1.id
    LEFT JOIN courses c2 ON sa.second_choice_course_id = c2.id
    LEFT JOIN courses c3 ON sa.third_choice_course_id = c3.id
    LEFT JOIN colleges col1 ON c1.college_id = col1.id
    LEFT JOIN users reviewer ON sa.reviewed_by = reviewer.id
    $baseWhere
    ORDER BY sa.application_date DESC";

$stmt = $conn->prepare($applicationsQuery);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$applicationsResult = $stmt->get_result();

// Get courses for filter (only from Dean's college)
$coursesStmt = $conn->prepare("SELECT id, course_code, course_name FROM courses WHERE college_id = ? AND is_active = 1 ORDER BY course_name");
$coursesStmt->bind_param("i", $deanCollegeId);
$coursesStmt->execute();
$coursesResult = $coursesStmt->get_result();
$courses = [];
while ($row = $coursesResult->fetch_assoc()) {
    $courses[] = $row;
}

// Get departments for assignment (only from Dean's college)
$deptStmt = $conn->prepare("SELECT id, department_code, department_name FROM departments WHERE college_id = ? AND is_active = 1");
$deptStmt->bind_param("i", $deanCollegeId);
$deptStmt->execute();
$deptResult = $deptStmt->get_result();
$departments = [];
while ($row = $deptResult->fetch_assoc()) {
    $departments[] = $row;
}

// Get specific application for detailed view
$viewApplication = null;
if ($viewId > 0) {
    $viewStmt = $conn->prepare("SELECT sa.*, 
        c1.course_name as first_choice_name, c1.course_code as first_choice_code,
        c2.course_name as second_choice_name, c2.course_code as second_choice_code,
        c3.course_name as third_choice_name, c3.course_code as third_choice_code,
        selected_col.college_name as selected_college_name,
        col1.college_name as first_college_name,
        CONCAT(reviewer.first_name, ' ', reviewer.last_name) as reviewer_name
        FROM student_applications sa
        LEFT JOIN colleges selected_col ON sa.selected_college_id = selected_col.id
        INNER JOIN courses c1 ON sa.first_choice_course_id = c1.id
        LEFT JOIN courses c2 ON sa.second_choice_course_id = c2.id
        LEFT JOIN courses c3 ON sa.third_choice_course_id = c3.id
        LEFT JOIN colleges col1 ON c1.college_id = col1.id
        LEFT JOIN users reviewer ON sa.reviewed_by = reviewer.id
        WHERE sa.id = ? AND sa.selected_college_id = ?");
    $viewStmt->bind_param("ii", $viewId, $deanCollegeId);
    $viewStmt->execute();
    $viewResult = $viewStmt->get_result();
    if ($viewResult && $viewResult->num_rows > 0) {
        $viewApplication = $viewResult->fetch_assoc();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review Applications - <?php echo SITE_NAME; ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f5f7fa; }
        .navbar {
            background: linear-gradient(135deg, #9b59b6 0%, #8e44ad 100%);
            color: white;
            padding: 15px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .navbar h1 { font-size: 20px; }
        .navbar-right a {
            background: rgba(255,255,255,0.2);
            color: white;
            padding: 8px 20px;
            border-radius: 5px;
            text-decoration: none;
            transition: background 0.3s;
        }
        .navbar-right a:hover { background: rgba(255,255,255,0.3); }
        .container { max-width: 1400px; margin: 30px auto; padding: 0 30px; }
        .section { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .page-header { margin-bottom: 30px; }
        .page-title { font-size: 28px; color: #333; margin-bottom: 10px; }
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; font-size: 14px; }
        .alert-success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .college-badge {
            background: #e7f3ff;
            border-left: 4px solid #2196F3;
            padding: 15px;
            margin-bottom: 20px;
            border-radius: 5px;
        }
        .college-badge strong {
            color: #0c5460;
            font-size: 16px;
        }
        .filter-section { display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap; align-items: end; }
        .filter-group { flex: 1; min-width: 200px; }
        .filter-group label { display: block; margin-bottom: 5px; font-weight: 500; font-size: 14px; }
        .filter-group input, .filter-group select {
            width: 100%;
            padding: 10px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-size: 14px;
        }
        .filter-group input:focus, .filter-group select:focus { outline: none; border-color: #9b59b6; }
        .btn {
            padding: 10px 20px;
            border-radius: 5px;
            border: none;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s;
            text-decoration: none;
            display: inline-block;
        }
        .btn-primary { background-color: #9b59b6; color: white; }
        .btn-primary:hover { background-color: #8e44ad; }
        .btn-success { background-color: #27ae60; color: white; }
        .btn-success:hover { background-color: #229954; }
        .btn-warning { background-color: #f39c12; color: white; }
        .btn-warning:hover { background-color: #e67e22; }
        .btn-sm { padding: 6px 12px; font-size: 12px; }
        .table-container { overflow-x: auto; }
        .table { width: 100%; border-collapse: collapse; min-width: 1000px; }
        .table thead { background-color: #f8f9fa; }
        .table th {
            padding: 12px;
            text-align: left;
            font-weight: 600;
            color: #555;
            font-size: 14px;
            border-bottom: 2px solid #dee2e6;
        }
        .table td { padding: 12px; border-bottom: 1px solid #f0f0f0; font-size: 14px; }
        .table tbody tr:hover { background-color: #f8f9ff; }
        .badge { padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: 600; }
        .badge-pending { background-color: #fff3cd; color: #856404; }
        .badge-under_review { background-color: #d1ecf1; color: #0c5460; }
        .badge-approved { background-color: #d4edda; color: #155724; }
        .badge-declined { background-color: #f8d7da; color: #721c24; }
        .badge-enrolled { background-color: #e7e3ff; color: #5a3a7c; }
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0,0,0,0.5);
            overflow-y: auto;
        }
        .modal-content {
            background-color: white;
            margin: 2% auto;
            padding: 0;
            border-radius: 10px;
            width: 90%;
            max-width: 1000px;
            max-height: 90vh;
            overflow-y: auto;
        }
        .modal-header {
            background: linear-gradient(135deg, #9b59b6 0%, #8e44ad 100%);
            color: white;
            padding: 20px 30px;
            border-radius: 10px 10px 0 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .close-btn {
            font-size: 28px;
            font-weight: bold;
            color: white;
            cursor: pointer;
            background: none;
            border: none;
        }
        .close-btn:hover { opacity: 0.8; }
        .modal-body { padding: 30px; }
        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 25px;
        }
        .info-card {
            padding: 15px;
            background: #f8f9fa;
            border-radius: 8px;
            border-left: 4px solid #9b59b6;
        }
        .info-label {
            font-size: 12px;
            color: #666;
            text-transform: uppercase;
            margin-bottom: 5px;
            font-weight: 600;
        }
        .info-value { font-size: 16px; color: #333; font-weight: 500; }
        .section-divider {
            border-top: 2px solid #f0f0f0;
            margin: 25px 0;
            padding-top: 25px;
        }
        .section-subtitle {
            font-size: 18px;
            color: #9b59b6;
            margin-bottom: 15px;
            font-weight: 600;
        }
        .form-group { margin-bottom: 15px; }
        .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #333;
            font-weight: 500;
            font-size: 14px;
        }
        .form-group select, .form-group textarea {
            width: 100%;
            padding: 10px;
            border: 2px solid #e0e0e0;
            border-radius: 5px;
            font-size: 14px;
        }
        .form-group select:focus, .form-group textarea:focus {
            outline: none;
            border-color: #9b59b6;
        }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .action-buttons {
            display: flex;
            gap: 10px;
            margin-top: 20px;
            justify-content: flex-end;
        }
        .document-links {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 10px;
            margin-top: 15px;
        }
        .doc-link {
            padding: 10px 15px;
            background: #e7f3ff;
            border-left: 4px solid #2196F3;
            border-radius: 5px;
            text-decoration: none;
            color: #0c5460;
            font-size: 14px;
            transition: all 0.3s;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .doc-link:hover {
            background: #cce5ff;
            transform: translateX(5px);
        }
        .required { color: #e74c3c; }
    </style>
</head>
<body>
    <nav class="navbar">
        <h1>📋 Review Applications</h1>
        <div class="navbar-right">
            <a href="dashboard.php">← Back to Dashboard</a>
        </div>
    </nav>
    
    <div class="container">
        <div class="section">
            <div class="page-header">
                <h1 class="page-title">Student Application Review</h1>
                <p style="color: #666;">Review, approve, or decline student applications submitted to your college</p>
            </div>
            
            <div class="college-badge">
                <strong>🏛️ Showing applications for your college only</strong>
                <p style="margin-top: 5px; font-size: 14px; color: #0c5460;">
                    Students selected your college during their application process
                </p>
            </div>
            
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo $message; ?>
                </div>
            <?php endif; ?>
            
            <!-- Filters -->
            <form method="GET" action="">
                <div class="filter-section">
                    <div class="filter-group">
                        <label>Filter by Status:</label>
                        <select name="status" onchange="this.form.submit()">
                            <option value="">All Status</option>
                            <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                            <option value="under_review" <?php echo $statusFilter === 'under_review' ? 'selected' : ''; ?>>Under Review</option>
                            <option value="approved" <?php echo $statusFilter === 'approved' ? 'selected' : ''; ?>>Approved</option>
                            <option value="declined" <?php echo $statusFilter === 'declined' ? 'selected' : ''; ?>>Declined</option>
                            <option value="enrolled" <?php echo $statusFilter === 'enrolled' ? 'selected' : ''; ?>>Enrolled</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Filter by Course:</label>
                        <select name="course" onchange="this.form.submit()">
                            <option value="0">All Courses</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?php echo $course['id']; ?>" <?php echo $courseFilter == $course['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($course['course_code'] . ' - ' . $course['course_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label>Search:</label>
                        <input type="text" name="search" placeholder="App Number, Name, or Email" 
                               value="<?php echo htmlspecialchars($searchQuery); ?>">
                    </div>
                    <div>
                        <button type="submit" class="btn btn-primary">🔍 Search</button>
                        <a href="review_applications.php" class="btn btn-warning">Clear</a>
                    </div>
                </div>
            </form>
        </div>
        
        <!-- Applications Table -->
        <div class="section">
            <h3 style="margin-bottom: 15px;">Applications (<?php echo $applicationsResult->num_rows; ?>)</h3>
            
            <?php if ($applicationsResult->num_rows > 0): ?>
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>App Number</th>
                                <th>Applicant Name</th>
                                <th>Email</th>
                                <th>First Choice</th>
                                <th>GPA</th>
                                <th>Date Applied</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($app = $applicationsResult->fetch_assoc()): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($app['application_number']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($app['first_name'] . ' ' . $app['last_name']); ?></td>
                                    <td><?php echo htmlspecialchars($app['email']); ?></td>
                                    <td><?php echo htmlspecialchars($app['first_choice_code']); ?></td>
                                    <td><?php echo $app['general_average'] ? number_format($app['general_average'], 2) : 'N/A'; ?></td>
                                    <td><?php echo formatDate($app['application_date'], 'M d, Y'); ?></td>
                                    <td>
                                        <span class="badge badge-<?php echo $app['application_status']; ?>">
                                            <?php echo ucfirst(str_replace('_', ' ', $app['application_status'])); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <button class="btn btn-primary btn-sm" 
                                                onclick='viewApplication(<?php echo json_encode($app); ?>)'>
                                            View Details
                                        </button>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p style="text-align: center; color: #999; padding: 40px;">No applications found for your college</p>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- View Application Modal -->
    <div id="viewModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 id="modalTitle">Application Details</h2>
                <button class="close-btn" onclick="closeModal()">&times;</button>
            </div>
            <div class="modal-body" id="modalBody">
                <!-- Content populated by JavaScript -->
            </div>
        </div>
    </div>
    
    <script>
        const departments = <?php echo json_encode($departments); ?>;
        const courses = <?php echo json_encode($courses); ?>;
        
        function viewApplication(app) {
            const modal = document.getElementById('viewModal');
            const modalBody = document.getElementById('modalBody');
            
            let content = `
                <div class="college-badge">
                    <strong>🏛️ Selected College: ${app.selected_college_name || 'N/A'}</strong>
                </div>
                
                <div class="info-grid">
                    <div class="info-card">
                        <div class="info-label">Application Number</div>
                        <div class="info-value">${app.application_number}</div>
                    </div>
                    <div class="info-card">
                        <div class="info-label">Full Name</div>
                        <div class="info-value">${app.first_name} ${app.middle_name || ''} ${app.last_name} ${app.suffix || ''}</div>
                    </div>
                    <div class="info-card">
                        <div class="info-label">Date of Birth</div>
                        <div class="info-value">${new Date(app.date_of_birth).toLocaleDateString()}</div>
                    </div>
                    <div class="info-card">
                        <div class="info-label">Gender</div>
                        <div class="info-value">${app.gender}</div>
                    </div>
                    <div class="info-card">
                        <div class="info-label">Email</div>
                        <div class="info-value">${app.email}</div>
                    </div>
                    <div class="info-card">
                        <div class="info-label">Mobile Number</div>
                        <div class="info-value">${app.mobile_number}</div>
                    </div>
                </div>
                
                <div class="section-divider">
                    <h3 class="section-subtitle">📄 Uploaded Documents</h3>
                    <div class="document-links">
                        ${app.photo_path ? `<a href="../${app.photo_path}" target="_blank" class="doc-link">📷 ID Photo</a>` : ''}
                        ${app.birth_certificate_path ? `<a href="../${app.birth_certificate_path}" target="_blank" class="doc-link">📜 Birth Certificate</a>` : ''}
                        ${app.grade_10_card_path ? `<a href="../${app.grade_10_card_path}" target="_blank" class="doc-link">📊 Grade 10 Card</a>` : ''}
                        ${app.grade_11_card_path ? `<a href="../${app.grade_11_card_path}" target="_blank" class="doc-link">📊 Grade 11 Card</a>` : ''}
                        ${app.grade_12_card_path ? `<a href="../${app.grade_12_card_path}" target="_blank" class="doc-link">📊 Grade 12 Card</a>` : ''}
                        ${app.good_moral_path ? `<a href="../${app.good_moral_path}" target="_blank" class="doc-link">✅ Good Moral</a>` : ''}
                        ${app.form_137_path ? `<a href="../${app.form_137_path}" target="_blank" class="doc-link">📋 Form 137</a>` : ''}
                    </div>
                </div>
                
                <div class="section-divider">
                    <h3 class="section-subtitle">📚 Academic Background</h3>
                    <div class="info-grid">
                        <div class="info-card">
                            <div class="info-label">Senior High School</div>
                            <div class="info-value">${app.senior_high_school}</div>
                        </div>
                        <div class="info-card">
                            <div class="info-label">Year Graduated</div>
                            <div class="info-value">${app.senior_high_year_graduated}</div>
                        </div>
                        <div class="info-card">
                            <div class="info-label">Track</div>
                            <div class="info-value">${app.senior_high_track}</div>
                        </div>
                        <div class="info-card">
                            <div class="info-label">Strand</div>
                            <div class="info-value">${app.senior_high_strand}</div>
                        </div>
                        <div class="info-card" style="border-left-color: #27ae60;">
                            <div class="info-label">General Average</div>
                            <div class="info-value" style="color: #27ae60; font-size: 20px;">
                                ${app.general_average ? parseFloat(app.general_average).toFixed(2) : 'N/A'}
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="section-divider">
                    <h3 class="section-subtitle">🎯 Course Preferences</h3>
                    <div class="info-grid">
                        <div class="info-card" style="border-left-color: #27ae60;">
                            <div class="info-label">First Choice</div>
                            <div class="info-value">${app.first_choice_code} - ${app.first_choice_name}</div>
                        </div>
                        ${app.second_choice_name ? `
                        <div class="info-card" style="border-left-color: #3498db;">
                            <div class="info-label">Second Choice</div>
                            <div class="info-value">${app.second_choice_code} - ${app.second_choice_name}</div>
                        </div>` : ''}
                        ${app.third_choice_name ? `
                        <div class="info-card" style="border-left-color: #f39c12;">
                            <div class="info-label">Third Choice</div>
                            <div class="info-value">${app.third_choice_code} - ${app.third_choice_name}</div>
                        </div>` : ''}
                    </div>
                </div>
                
                <div class="section-divider">
                    <h3 class="section-subtitle">✏️ Update Application Status</h3>
                    <form method="POST" action="">
                        <input type="hidden" name="application_id" value="${app.id}">
                        
                        <div class="form-group">
                            <label>Change Status <span class="required">*</span>:</label>
                            <select name="new_status" required>
                                <option value="">Select Status</option>
                                <option value="pending" ${app.application_status === 'pending' ? 'selected' : ''}>Pending</option>
                                <option value="under_review" ${app.application_status === 'under_review' ? 'selected' : ''}>Under Review</option>
                                <option value="approved" ${app.application_status === 'approved' ? 'selected' : ''}>Approve</option>
                                <option value="declined" ${app.application_status === 'declined' ? 'selected' : ''}>Decline</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label>Assign to Course (for Approved) <span class="required">*</span>:</label>
                            <select name="assigned_course_id" required>
                                <option value="">Select Course</option>
                                ${courses.map(c => `<option value="${c.id}" ${app.assigned_course_id == c.id ? 'selected' : ''}>${c.course_code} - ${c.course_name}</option>`).join('')}
                            </select>
                            <small style="color: #666;">Select the final course assignment from your college's programs</small>
                        </div>
                        
                        <div class="form-group">
                            <label>Remarks:</label>
                            <textarea name="remarks" placeholder="Add any remarks...">${app.remarks || ''}</textarea>
                        </div>
                        
                        <div class="form-group">
                            <label>Decline Reason (if declining):</label>
                            <textarea name="decline_reason" placeholder="Reason for declining...">${app.decline_reason || ''}</textarea>
                        </div>
                        
                        <div class="action-buttons">
                            <button type="button" class="btn btn-warning" onclick="closeModal()">Cancel</button>
                            <button type="submit" name="change_status" class="btn btn-success">Update Status</button>
                        </div>
                    </form>
                </div>
            `;
            
            modalBody.innerHTML = content;
            modal.style.display = 'block';
        }
        
        function closeModal() {
            document.getElementById('viewModal').style.display = 'none';
        }
        
        window.onclick = function(event) {
            const modal = document.getElementById('viewModal');
            if (event.target == modal) closeModal();
        }
        
        <?php if ($viewApplication): ?>
        viewApplication(<?php echo json_encode($viewApplication); ?>);
        <?php endif; ?>
    </script>
</body>
</html>