<?php
// PHP Core: Authentication, Authorization, and Database Connection
require_once '../config.php';
startSecureSession();
requireRole(['admin', 'registrar']); // Grant access to Registrar as well, given the nature of the task

$db = Database::getInstance();
$user = getCurrentUser();

$message = '';
$messageType = '';
$tempPassword = 'Student@123'; // Temporary password for new student accounts

// Helper function to generate a strong password (can be placed in config.php)
if (!function_exists('generateTempPassword')) {
    function generateTempPassword() {
        return 'Student' . date('Y');
    }
}


// ------------------------------------
// 1. Handle Application Approval
// ------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_application'])) {
    $applicationId = intval($_POST['application_id']);
    
    // 1. Fetch application details
    $appQuery = "SELECT * FROM student_applications WHERE id = '$applicationId' AND status = 'pending'";
    $appResult = $db->query($appQuery);
    
    if ($appResult && $appResult->num_rows === 1) {
        $application = $appResult->fetch_assoc();
        
        $applicantEmail = $application['email'];
        $applicantFirstName = $application['first_name'];
        $applicantLastName = $application['last_name'];
        $applicantStudentId = sanitize($application['proposed_student_id']);
        $applicantCollegeId = intval($application['first_choice_college_id']);
        $hashedPassword = password_hash($tempPassword, PASSWORD_DEFAULT); // Use temp password
        
        try {
            // Start a transaction to ensure both user creation and application update succeed
            $db->begin_transaction();
            
            // A. Check if user already exists (by email or proposed_student_id)
            $checkUserQuery = "SELECT id FROM users WHERE user_id = '{$db->escape($applicantStudentId)}' OR email = '{$db->escape($applicantEmail)}'";
            $checkUserResult = $db->query($checkUserQuery);

            if ($checkUserResult && $checkUserResult->num_rows > 0) {
                // User account already exists. Update the application status only.
                $existingUser = $checkUserResult->fetch_assoc();
                $newUserId = $existingUser['id'];
                
                $message = 'Application approved, but a user with the same ID or email already existed. Existing account was linked.';
                $messageType = 'warning';
                
            } else {
                // B. Create new user account for the student
                $insertUserQuery = "INSERT INTO users (user_id, email, password, first_name, last_name, role, college_id, is_active, created_at, contact_number, address)
                    VALUES (
                        '{$db->escape($applicantStudentId)}', 
                        '{$db->escape($applicantEmail)}', 
                        '{$db->escape($hashedPassword)}', 
                        '{$db->escape($applicantFirstName)}', 
                        '{$db->escape($applicantLastName)}', 
                        'student', 
                        '$applicantCollegeId', 
                        1, 
                        NOW(),
                        '{$db->escape($application['contact_number'])}',
                        '{$db->escape($application['address'])}'
                    )";
                
                if (!$db->query($insertUserQuery)) {
                    throw new Exception('Failed to create student user account.');
                }
                $newUserId = $db->getLastInsertId();
                
                // C. Set success message for new user creation
                $message = "Application **approved** successfully! New Student User Account created with ID: **{$applicantStudentId}** and temporary password: **{$tempPassword}**.";
                $messageType = 'success';
            }
            
            // D. Update application status
            $updateAppQuery = "UPDATE student_applications 
                               SET status = 'approved', 
                                   reviewed_by = '{$user['id']}', 
                                   reviewed_at = NOW(), 
                                   linked_user_id = '$newUserId'
                               WHERE id = '$applicationId'";
                               
            if (!$db->query($updateAppQuery)) {
                 throw new Exception('Failed to update application status.');
            }
            
            // E. Commit transaction and log action
            $db->commit();
            logAction('Approved Student Application', 'student_applications', $applicationId, json_encode(['linked_user_id' => $newUserId]));
            
        } catch (Exception $e) {
            $db->rollback();
            $message = 'Approval failed: ' . $e->getMessage();
            $messageType = 'error';
        }
        
    } else {
        $message = 'Error: Application not found or already processed.';
        $messageType = 'error';
    }
}


// ------------------------------------
// 2. Handle Application Rejection
// ------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reject_application'])) {
    $applicationId = intval($_POST['application_id']);
    $reason = isset($_POST['rejection_reason']) ? sanitize($_POST['rejection_reason']) : 'No specific reason provided.';
    
    $updateQuery = "UPDATE student_applications 
                    SET status = 'rejected', 
                        rejection_reason = '{$db->escape($reason)}',
                        reviewed_by = '{$user['id']}', 
                        reviewed_at = NOW()
                    WHERE id = '$applicationId' AND status = 'pending'";

    if ($db->query($updateQuery)) {
        if ($db->getAffectedRows() > 0) {
            $message = 'Application rejected successfully.';
            $messageType = 'warning';
            logAction('Rejected Student Application', 'student_applications', $applicationId, json_encode(['reason' => $reason]));
        } else {
            $message = 'Error: Application not found or already processed.';
            $messageType = 'error';
        }
    } else {
        $message = 'Failed to reject application: ' . $db->getError();
        $messageType = 'error';
    }
}


// ------------------------------------
// 3. Fetch Data for Display
// ------------------------------------
$statusFilter = isset($_GET['status']) ? sanitize($_GET['status']) : 'pending';

$applicationsQuery = "SELECT 
    sa.*,
    c.college_name as first_college,
    co.course_name as first_course,
    u.first_name as reviewer_first_name,
    u.last_name as reviewer_last_name
FROM student_applications sa
LEFT JOIN colleges c ON sa.first_choice_college_id = c.id
LEFT JOIN courses co ON sa.first_choice_course_id = co.id
LEFT JOIN users u ON sa.reviewed_by = u.id
WHERE sa.status = '{$db->escape($statusFilter)}'
ORDER BY sa.applied_at ASC";

$applicationsResult = $db->query($applicationsQuery);


// ------------------------------------
// 4. HTML/Design Structure
// ------------------------------------
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review Student Applications | Admin</title>
    <style>
        body { font-family: Arial, sans-serif; background-color: #f4f7f6; color: #333; }
        .container { width: 95%; max-width: 1200px; margin: 20px auto; padding: 20px; background-color: #fff; border-radius: 8px; box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1); }
        h1 { color: #1e7040; margin-bottom: 20px; border-bottom: 2px solid #eee; padding-bottom: 10px; }
        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
        .header a { text-decoration: none; color: #fff; background-color: #1e7040; padding: 10px 15px; border-radius: 5px; }
        .table-container { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #ddd; }
        th { background-color: #f1f1f1; color: #1e7040; }
        tr:hover { background-color: #f9f9f9; }
        .btn { padding: 8px 12px; border: none; border-radius: 5px; cursor: pointer; text-decoration: none; display: inline-block; margin: 2px; font-size: 14px; }
        .btn-success { background-color: #28a745; color: white; }
        .btn-danger { background-color: #dc3545; color: white; }
        .btn-info { background-color: #17a2b8; color: white; }
        .btn-warning { background-color: #ffc107; color: #333; }
        .alert { padding: 15px; border-radius: 5px; margin-bottom: 20px; }
        .alert-success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .alert-warning { background-color: #fff3cd; color: #856404; border: 1px solid #ffeeba; } 
        /* Modal Styles */
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4); }
        .modal-content { background-color: #fefefe; margin: 10% auto; padding: 30px; border: 1px solid #888; width: 80%; max-width: 600px; border-radius: 8px; position: relative; }
        .close-btn { color: #aaa; float: right; font-size: 28px; font-weight: bold; }
        .close-btn:hover, .close-btn:focus { color: #000; text-decoration: none; cursor: pointer; } 
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 5px; font-weight: bold; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; } 
        .badge-pending { background-color: #ffc107; color: #333; padding: 4px 8px; border-radius: 4px; font-weight: bold; font-size: 12px; }
        .badge-approved { background-color: #28a745; color: white; padding: 4px 8px; border-radius: 4px; font-weight: bold; font-size: 12px; }
        .badge-rejected { background-color: #dc3545; color: white; padding: 4px 8px; border-radius: 4px; font-weight: bold; font-size: 12px; }
    </style>
</head>
<body>
    
    <div class="container">
        <h1>Student Application Review</h1>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType === 'error' ? 'error' : ($messageType === 'warning' ? 'warning' : 'success'); ?>">
                <?php echo $message; ?>
            </div>
        <?php endif; ?>

        <div class="header">
            <div>
                <a href="?status=pending" class="btn btn-<?php echo $statusFilter === 'pending' ? 'success' : 'info'; ?>">Pending (<?php echo $db->getCount('student_applications', "status='pending'"); ?>)</a>
                <a href="?status=approved" class="btn btn-<?php echo $statusFilter === 'approved' ? 'success' : 'info'; ?>">Approved (<?php echo $db->getCount('student_applications', "status='approved'"); ?>)</a>
                <a href="?status=rejected" class="btn btn-<?php echo $statusFilter === 'rejected' ? 'success' : 'info'; ?>">Rejected (<?php echo $db->getCount('student_applications', "status='rejected'"); ?>)</a>
            </div>
            </div>

        <h2><?php echo ucfirst($statusFilter); ?> Applications</h2>

        <div class="table-container">
            <?php if ($applicationsResult && $applicationsResult->num_rows > 0): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Application ID</th>
                            <th>Applicant Name</th>
                            <th>Email</th>
                            <th>Course Choice</th>
                            <th>College</th>
                            <th>Date Applied</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($app = $applicationsResult->fetch_assoc()): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($app['id']); ?></td>
                                <td><?php echo htmlspecialchars($app['last_name'] . ', ' . $app['first_name']); ?></td>
                                <td><?php echo htmlspecialchars($app['email']); ?></td>
                                <td><?php echo htmlspecialchars($app['first_course'] ?? 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars($app['first_college'] ?? 'N/A'); ?></td>
                                <td><?php echo formatDate($app['applied_at']); ?></td>
                                <td>
                                    <span class="badge badge-<?php echo $app['status']; ?>"><?php echo strtoupper($app['status']); ?></span>
                                </td>
                                <td>
                                    <button class="btn btn-info" 
                                            onclick="openDetailsModal(<?php echo htmlspecialchars(json_encode($app)); ?>)">
                                        Details
                                    </button>
                                    
                                    <?php if ($app['status'] === 'pending'): ?>
                                        <button class="btn btn-success" 
                                                onclick="confirmAction(<?php echo $app['id']; ?>, 'approve', 'approveModal')">
                                            Approve
                                        </button>
                                        <button class="btn btn-danger" 
                                                onclick="confirmAction(<?php echo $app['id']; ?>, 'reject', 'rejectModal')">
                                            Reject
                                        </button>
                                    <?php endif; ?>

                                    <?php if ($app['status'] !== 'pending' && $app['reviewed_by']): ?>
                                        <span style="font-size: 12px; color: #666;">Reviewed by: <?php echo htmlspecialchars($app['reviewer_first_name'] . ' ' . $app['reviewer_last_name']); ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p style="text-align: center; color: #999; padding: 20px;">No <?php echo $statusFilter; ?> applications found.</p>
            <?php endif; ?>
        </div>
    </div>


    <div id="detailsModal" class="modal">
        <div class="modal-content">
            <span class="close-btn" onclick="closeModal('detailsModal')">&times;</span>
            <h2>Application Details (<span id="modal-app-id"></span>)</h2>
            <div id="appDetailsContent">
                </div>
            <div style="margin-top: 20px; text-align: right;">
                <button type="button" class="btn btn-warning" onclick="closeModal('detailsModal')">Close</button>
            </div>
        </div>
    </div>

    <div id="rejectModal" class="modal">
        <div class="modal-content">
            <span class="close-btn" onclick="closeModal('rejectModal')">&times;</span>
            <h2>Reject Application Confirmation</h2>
            <form method="POST">
                <input type="hidden" name="application_id" id="reject_app_id">
                <input type="hidden" name="reject_application" value="1">
                <p>Are you sure you want to **reject** Application ID: <strong id="reject-display-id"></strong>?</p>
                <div class="form-group">
                    <label for="rejection_reason">Reason for Rejection (Optional but recommended):</label>
                    <textarea name="rejection_reason" id="rejection_reason" rows="3" placeholder="E.g., Incomplete requirements, failed entrance exam, or lack of slots in the chosen course."></textarea>
                </div>
                <div style="display: flex; gap: 10px; margin-top: 20px; justify-content: flex-end;">
                    <button type="submit" class="btn btn-danger">Confirm Rejection</button>
                    <button type="button" class="btn btn-warning" onclick="closeModal('rejectModal')">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div id="approveModal" class="modal">
        <div class="modal-content">
            <span class="close-btn" onclick="closeModal('approveModal')">&times;</span>
            <h2>Approve Application Confirmation</h2>
            <form method="POST">
                <input type="hidden" name="application_id" id="approve_app_id">
                <input type="hidden" name="approve_application" value="1">
                <p>Are you sure you want to **approve** Application ID: <strong id="approve-display-id"></strong>?</p>
                <p style="color: red; font-weight: bold;">⚠️ Approval will create a new Student User Account (if one doesn't exist) with ID: <span id="approve-student-id"></span> and the temporary password: **<?php echo $tempPassword; ?>**.</p>
                <div style="display: flex; gap: 10px; margin-top: 20px; justify-content: flex-end;">
                    <button type="submit" class="btn btn-success">Confirm Approval</button>
                    <button type="button" class="btn btn-warning" onclick="closeModal('approveModal')">Cancel</button>
                </div>
            </form>
        </div>
    </div>


    <script>
        function closeModal(modalId) {
            document.getElementById(modalId).style.display = 'none';
        }

        function confirmAction(id, actionType, modalId) {
            if (actionType === 'approve') {
                // For approval, we should ideally fetch the proposed student ID first, but for simplicity, we rely on the DB logic.
                // We'll just display the application ID for confirmation.
                document.getElementById('approve_app_id').value = id;
                document.getElementById('approve-display-id').textContent = id;
                document.getElementById('approveModal').style.display = 'block';
            } else if (actionType === 'reject') {
                document.getElementById('reject_app_id').value = id;
                document.getElementById('reject-display-id').textContent = id;
                document.getElementById('rejectModal').style.display = 'block';
            }
        }
        
        function openDetailsModal(app) {
            document.getElementById('modal-app-id').textContent = app.id;
            
            // Generate content for the details modal
            let content = `
                <div class="form-grid">
                    <div class="form-group"><strong>Full Name:</strong> ${app.first_name} ${app.last_name}</div>
                    <div class="form-group"><strong>Email:</strong> ${app.email}</div>
                    <div class="form-group"><strong>Contact #:</strong> ${app.contact_number || 'N/A'}</div>
                    <div class="form-group"><strong>Date of Birth:</strong> ${app.date_of_birth || 'N/A'}</div>
                </div>
                <div style="margin-top: 15px;">
                    <div class="form-group"><strong>Address:</strong> ${app.address || 'N/A'}</div>
                    <div class="form-group"><strong>Proposed Student ID:</strong> ${app.proposed_student_id || 'N/A'}</div>
                </div>
                <h3 style="margin-top: 20px; border-bottom: 1px dashed #eee; padding-bottom: 5px;">Course Choices</h3>
                <div class="form-group"><strong>1st Choice College:</strong> ${app.first_college || 'N/A'}</div>
                <div class="form-group"><strong>1st Choice Course:</strong> ${app.first_course || 'N/A'}</div>
                <h3 style="margin-top: 20px; border-bottom: 1px dashed #eee; padding-bottom: 5px;">Application Status</h3>
                <div class="form-grid">
                    <div class="form-group"><strong>Status:</strong> <span class="badge badge-${app.status}">${app.status.toUpperCase()}</span></div>
                    <div class="form-group"><strong>Applied On:</strong> ${app.applied_at ? new Date(app.applied_at).toLocaleDateString() : 'N/A'}</div>
                </div>
                ${app.status !== 'pending' ? `<div class="form-group"><strong>Reviewed On:</strong> ${app.reviewed_at ? new Date(app.reviewed_at).toLocaleString() : 'N/A'}</div>` : ''}
                ${app.status === 'rejected' && app.rejection_reason ? `<div class="form-group"><strong>Rejection Reason:</strong> ${app.rejection_reason}</div>` : ''}
            `;
            
            document.getElementById('appDetailsContent').innerHTML = content;
            document.getElementById('detailsModal').style.display = 'block';
        }

        // Close modals when clicking outside
        window.onclick = function(event) {
            const modals = document.querySelectorAll('.modal');
            modals.forEach(modal => {
                if (event.target == modal) {
                    modal.style.display = 'none';
                }
            });
        }
    </script>
</body>
</html>