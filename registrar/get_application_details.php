<?php
require_once '../config.php';
startSecureSession();
requireRole(['registrar', 'admin']);

$db = Database::getInstance();
$conn = $db->getConnection();

if (!isset($_GET['id'])) {
    echo "No application ID provided.";
    exit;
}

$appId = (int)$_GET['id'];

// Check if basic info only is requested (for schedule modal)
$isBasicInfo = isset($_GET['basic']) && $_GET['basic'] == 1;

if ($isBasicInfo) {
    // Return minimal JSON data for scheduling
    $basicSql = "SELECT 
        application_number, first_name, last_name,
        col.college_code, c.course_code
        FROM student_applications sa
        LEFT JOIN colleges col ON sa.selected_college_id = col.id
        LEFT JOIN courses c ON sa.first_choice_course_id = c.id
        WHERE sa.id = ?";
    
    $stmt = $conn->prepare($basicSql);
    $stmt->bind_param("i", $appId);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    
    header('Content-Type: application/json');
    echo json_encode($result);
    exit;
}

// Full application details query
$sql = "SELECT sa.*, 
        col.college_name, col.college_code,
        c.course_name, c.course_code,
        c2.course_name as second_choice_name, c2.course_code as second_choice_code,
        c3.course_name as third_choice_name, c3.course_code as third_choice_code,
        CONCAT(u.first_name, ' ', u.last_name) as reviewer_name
        FROM student_applications sa
        LEFT JOIN colleges col ON sa.selected_college_id = col.id
        LEFT JOIN courses c ON sa.first_choice_course_id = c.id
        LEFT JOIN courses c2 ON sa.second_choice_course_id = c2.id
        LEFT JOIN courses c3 ON sa.third_choice_course_id = c3.id
        LEFT JOIN users u ON sa.reviewed_by = u.id
        WHERE sa.id = ?";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $appId);
$stmt->execute();
$app = $stmt->get_result()->fetch_assoc();

if (!$app) {
    echo "Application not found.";
    exit;
}
?>

<div class="application-details">
    <!-- Header -->
    <div class="app-header">
        <div class="app-title">
            <h3>Application #<?php echo htmlspecialchars($app['application_number']); ?></h3>
            <span class="app-date">Submitted: <?php echo date('M d, Y', strtotime($app['application_date'])); ?></span>
        </div>
        <span class="status-badge status-<?php echo $app['application_status']; ?>">
            <?php echo ucwords(str_replace('_', ' ', $app['application_status'])); ?>
        </span>
    </div>

    <!-- Main Information Grid -->
    <div class="details-grid">
        <!-- Personal Info -->
        <div class="detail-section">
            <h4>👤 Personal Information</h4>
            <div class="info-grid">
                <div class="info-item">
                    <label>Name</label>
                    <span><?php echo htmlspecialchars($app['first_name'] . ' ' . $app['last_name']); ?></span>
                </div>
                <div class="info-item">
                    <label>Birth Date</label>
                    <span><?php echo date('M d, Y', strtotime($app['date_of_birth'])); ?></span>
                </div>
                <div class="info-item">
                    <label>Contact</label>
                    <span><?php echo htmlspecialchars($app['mobile_number']); ?></span>
                </div>
                <div class="info-item">
                    <label>Email</label>
                    <span><?php echo htmlspecialchars($app['email']); ?></span>
                </div>
            </div>
        </div>

        <!-- Academic Info -->
        <div class="detail-section">
            <h4>🎓 Course Selection</h4>
            <div class="info-grid">
                <div class="info-item full-width">
                    <label>Selected College</label>
                    <span><?php echo htmlspecialchars($app['college_code'] . ' - ' . $app['college_name']); ?></span>
                </div>
                <div class="info-item full-width">
                    <label>First Choice</label>
                    <span><?php echo htmlspecialchars($app['course_code'] . ' - ' . $app['course_name']); ?></span>
                </div>
            </div>
        </div>

        <!-- Educational Background -->
        <div class="detail-section">
            <h4>📚 Educational Background</h4>
            <div class="info-grid">
                <div class="info-item full-width">
                    <label>Senior High School</label>
                    <span>
                        <?php echo htmlspecialchars($app['senior_high_school']); ?><br>
                        <small><?php echo htmlspecialchars($app['senior_high_strand']); ?> Strand</small>
                    </span>
                </div>
                <div class="info-item">
                    <label>Grade 12 Average</label>
                    <span class="grade"><?php echo number_format($app['grade_12_average'], 2); ?></span>
                </div>
            </div>
        </div> 
        
        <!-- Documents -->
        <div class="detail-section">
            <h4>📎 Documents</h4>
            <div class="document-grid">
                <?php
                $documents = [
                    'photo' => '2x2 Photo',
                    'birth_certificate' => 'Birth Certificate',
                    'grade_10_card' => 'Grade 10 Card',
                    'grade_11_card' => 'Grade 11 Card',
                    'grade_12_card' => 'Grade 12 Card',
                    'good_moral' => 'Good Moral',
                    'form_137' => 'Form 137'
                ];
                foreach ($documents as $field => $label):
                    if ($app[$field . '_path']):
                ?>
                    <a href="../<?php echo htmlspecialchars($app[$field . '_path']); ?>" 
                       target="_blank" 
                       class="document-link">
                        <?php echo $label; ?> 📄
                    </a>
                <?php 
                    endif;
                endforeach; 
                ?>
            </div>
        </div>

        <!-- Exam Details if scheduled -->
        <?php if ($app['exam_scheduled']): ?>
        <div class="detail-section highlight">
            <h4>📅 Examination Schedule</h4>
            <div class="info-grid">
                <div class="info-item">
                    <label>Date</label>
                    <span><?php echo date('M d, Y', strtotime($app['exam_date'])); ?></span>
                </div>
                <div class="info-item">
                    <label>Time</label>
                    <span><?php echo date('h:i A', strtotime($app['exam_time'])); ?></span>
                </div>
                <div class="info-item">
                    <label>Room</label>
                    <span><?php echo htmlspecialchars($app['exam_room']); ?></span>
                </div>
                <div class="info-item">
                    <label>Batch</label>
                    <span><?php echo htmlspecialchars($app['exam_batch']); ?></span>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<style>
.application-details {
    font-family: 'Segoe UI', sans-serif;
    max-width: 800px;
    margin: 0 auto;
}

.app-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    padding-bottom: 15px;
    border-bottom: 2px solid #eee;
}

.app-title h3 { margin: 0; color: #333; }
.app-date { color: #666; font-size: 13px; }

.details-grid {
    display: grid;
    gap: 20px;
}

.detail-section {
    background: #f8f9fa;
    padding: 15px;
    border-radius: 8px;
}

.detail-section h4 {
    margin: 0 0 10px 0;
    color: #333;
    font-size: 16px;
}

.info-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 10px;
}

.info-item {
    font-size: 13px;
}

.info-item.full-width {
    grid-column: 1 / -1;
}

.info-item label {
    display: block;
    color: #666;
    margin-bottom: 3px;
    font-size: 12px;
}

.info-item span {
    color: #333;
    font-weight: 500;
}

.info-item small {
    color: #666;
    font-size: 12px;
}

.document-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 10px;
}

.document-link {
    display: inline-block;
    padding: 8px 12px;
    background: #fff;
    border: 1px solid #ddd;
    border-radius: 4px;
    color: #007bff;
    text-decoration: none;
    font-size: 12px;
    text-align: center;
}

.document-link:hover {
    background: #f8f9fa;
    border-color: #007bff;
}

.highlight {
    background: #e7f3ff;
    border-left: 3px solid #007bff;
}

.grade {
    font-size: 16px;
    color: #28a745;
    font-weight: bold;
}
</style>