<?php
require_once '../config.php';
startSecureSession();
requireRole(['dean', 'admin']); 

$db = Database::getInstance();
$message = "";

// Get dean's college (assuming dean is assigned to a college_id)
$college_id = isset($_SESSION['user']['college_id']) ? intval($_SESSION['user']['college_id']) : 0;

// ✅ Handle Add Department
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_department'])) {
    $dept_name = sanitize($_POST['department_name']);
    $dept_code = sanitize($_POST['department_code']);
    $chairperson_id = intval($_POST['chairperson_id']);

    $sql = "INSERT INTO departments (department_name, department_code, college_id, chairperson_id, is_active) 
            VALUES ('$dept_name', '$dept_code', '$college_id', " . ($chairperson_id > 0 ? $chairperson_id : "NULL") . ", 1)";
    if ($db->query($sql)) {
        $message = "✅ Department added successfully.";
    } else {
        $message = "⚠️ Failed to add department.";
    }
}

// ✅ Handle Update Department
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_department'])) {
    $dept_id = intval($_POST['dept_id']);
    $dept_name = sanitize($_POST['department_name']);
    $dept_code = sanitize($_POST['department_code']);
    $chairperson_id = intval($_POST['chairperson_id']);
    $is_active = isset($_POST['is_active']) ? 1 : 0;

    $sql = "UPDATE departments 
            SET department_name = '$dept_name',
                department_code = '$dept_code',
                chairperson_id = " . ($chairperson_id > 0 ? $chairperson_id : "NULL") . ",
                is_active = $is_active
            WHERE id = $dept_id AND college_id = $college_id";
    if ($db->query($sql)) {
        $message = "✅ Department updated successfully.";
    } else {
        $message = "⚠️ Failed to update department.";
    }
}

// ✅ Fetch departments for this college
if ($college_id <= 0) {
    $departments = false; // nothing to query
    $message = "⚠️ No college assigned to this account. Please contact system admin.";
} else {
    $query = "SELECT d.*, u.first_name, u.last_name
              FROM departments d
              LEFT JOIN users u ON d.chairperson_id = u.id
              WHERE d.college_id = $college_id";
    $departments = $db->query($query);
}

// ✅ Fetch available chairpersons
$chairpersons = $db->query("SELECT id, first_name, last_name FROM users WHERE role = 'chairperson' AND is_active = 1");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Departments - <?php echo SITE_NAME; ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body { font-family: Arial, sans-serif; background: #f4f6f9;}
        .navbar {
            background: linear-gradient(135deg, #9b59b6 0%, #8e44ad 100%);
            color: white;
            padding: 15px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        
        .navbar h1 {
            font-size: 20px;
            color: white;
        }
        
        .navbar-right a {
            background: rgba(255,255,255,0.2);
            color: white;
            padding: 8px 20px;
            border-radius: 5px;
            text-decoration: none;
            transition: background 0.3s;
        }
        
        .navbar-right a:hover {
            background: rgba(255,255,255,0.3);
        }
        
        .container {
            max-width: 1400px;
            margin: 30px auto;
            padding: 0 30px;
        }
        h1 { color: #333; }
        .message { padding: 10px; margin-bottom: 20px; border-radius: 5px; }
        .success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; background: #fff; }
        th, td { padding: 12px; border: 1px solid #ddd; text-align: left; }
        th { background: #667eea; color: white; }
        tr:nth-child(even) { background: #f9f9f9; }
        .form-inline input, .form-inline select { padding: 6px; margin-right: 5px; }
        .btn { padding: 6px 12px; border: none; border-radius: 4px; cursor: pointer; }
        .btn-add { background: #27ae60; color: white; }
        .btn-update { background: #2980b9; color: white; }
    </style>
</head>
<body>
    
    <nav class="navbar">
        <h1>🏫 Manage Departments</h1>
        <div class="navbar-right">
            <a href="dashboard.php">← Back to Dashboard</a>
        </div>
    </nav>

    <div class="container">
        <h1>🏫 Manage Departments</h1>

        <?php if ($message): ?>
            <div class="message success"><?php echo $message; ?></div>
        <?php endif; ?>

        <!-- Add Department Form -->
        <h2>Add New Department</h2>
        <form method="POST" class="form-inline">
            <input type="text" name="department_name" placeholder="Department Name" required>
            <input type="text" name="department_code" placeholder="Dept Code (e.g., CPE)" required>
            <select name="chairperson_id">
                <option value="">-- Assign Chairperson --</option>
                <?php while ($cp = $chairpersons->fetch_assoc()): ?>
                    <option value="<?php echo $cp['id']; ?>">
                        <?php echo $cp['first_name'] . " " . $cp['last_name']; ?>
                    </option>
                <?php endwhile; ?>
            </select>
            <button type="submit" name="add_department" class="btn btn-add">Add Department</button>
        </form>

        <!-- List of Departments -->
        <h2>Existing Departments</h2>
        <table>
            <tr>
                <th>ID</th>
                <th>Department</th>
                <th>Code</th>
                <th>Chairperson</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
            <?php if ($departments && $departments->num_rows > 0): ?>
                <?php while ($row = $departments->fetch_assoc()): ?>
                    <tr>
                        <form method="POST">
                            <td><?php echo $row['id']; ?>
                                <input type="hidden" name="dept_id" value="<?php echo $row['id']; ?>">
                            </td>
                            <td><input type="text" name="department_name" value="<?php echo htmlspecialchars($row['department_name']); ?>"></td>
                            <td><input type="text" name="department_code" value="<?php echo htmlspecialchars($row['department_code']); ?>"></td>
                            <td>
                                <select name="chairperson_id">
                                    <option value="">-- None --</option>
                                    <?php
                                    $chairpersons->data_seek(0); // reset pointer
                                    while ($cp = $chairpersons->fetch_assoc()):
                                    ?>
                                        <option value="<?php echo $cp['id']; ?>" <?php echo ($row['chairperson_id'] == $cp['id']) ? 'selected' : ''; ?>>
                                            <?php echo $cp['first_name'] . " " . $cp['last_name']; ?>
                                        </option>
                                    <?php endwhile; ?>
                                </select>
                            </td>
                            <td>
                                <input type="checkbox" name="is_active" <?php echo $row['is_active'] ? 'checked' : ''; ?>>
                                <?php echo $row['is_active'] ? 'Active' : 'Inactive'; ?>
                            </td>
                            <td><button type="submit" name="update_department" class="btn btn-update">Update</button></td>
                        </form>
                    </tr>
                <?php endwhile; ?>
            <?php else: ?>
                <tr><td colspan="6">No departments found.</td></tr>
            <?php endif; ?>
        </table>
    </div>
    
</body>
</html>
