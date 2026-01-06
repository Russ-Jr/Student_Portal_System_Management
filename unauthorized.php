<?php
require_once 'config.php';
startSecureSession();

// If not logged in, redirect to index
if (!isLoggedIn()) {
    header('Location: index.php');
    exit();
}

$user = getCurrentUser();
$userRole = ucfirst($_SESSION['role']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Access Denied - <?php echo SITE_NAME; ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        
        .error-container {
            background: white;
            border-radius: 15px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            overflow: hidden;
            max-width: 600px;
            width: 100%;
            text-align: center;
        }
        
        .error-header {
            background: linear-gradient(135deg, #e74c3c 0%, #c0392b 100%);
            color: white;
            padding: 40px 30px;
        }
        
        .error-icon {
            font-size: 80px;
            margin-bottom: 20px;
            animation: shake 0.5s ease-in-out;
        }
        
        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            25% { transform: translateX(-10px); }
            75% { transform: translateX(10px); }
        }
        
        .error-code {
            font-size: 72px;
            font-weight: bold;
            margin-bottom: 10px;
        }
        
        .error-title {
            font-size: 28px;
            margin-bottom: 10px;
        }
        
        .error-body {
            padding: 40px 30px;
        }
        
        .error-message {
            font-size: 16px;
            color: #666;
            margin-bottom: 20px;
            line-height: 1.6;
        }
        
        .user-info {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 25px;
            border-left: 4px solid #667eea;
        }
        
        .user-info-title {
            font-size: 14px;
            color: #666;
            margin-bottom: 5px;
        }
        
        .user-info-value {
            font-size: 16px;
            font-weight: 600;
            color: #333;
        }
        
        .actions {
            display: flex;
            gap: 15px;
            justify-content: center;
            flex-wrap: wrap;
        }
        
        .btn {
            padding: 12px 30px;
            border-radius: 8px;
            border: none;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s;
            text-decoration: none;
            display: inline-block;
        }
        
        .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        
        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
        }
        
        .btn-secondary {
            background: #f8f9fa;
            color: #333;
            border: 2px solid #e0e0e0;
        }
        
        .btn-secondary:hover {
            background: #e9ecef;
            border-color: #adb5bd;
        }
        
        .error-footer {
            background: #f8f9fa;
            padding: 20px;
            font-size: 12px;
            color: #666;
        }
        
        .help-text {
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #e0e0e0;
            font-size: 14px;
            color: #999;
        }
        
        .help-text a {
            color: #667eea;
            text-decoration: none;
        }
        
        .help-text a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <div class="error-container">
        <div class="error-header">
            <div class="error-icon">🚫</div>
            <div class="error-code">403</div>
            <div class="error-title">Access Denied</div>
        </div>
        
        <div class="error-body">
            <div class="error-message">
                <strong>Sorry!</strong> You don't have permission to access this page.
                This area is restricted to specific user roles only.
            </div>
            
            <div class="user-info">
                <div class="user-info-title">You are currently logged in as:</div>
                <div class="user-info-value">
                    <?php echo $user['first_name'] . ' ' . $user['last_name']; ?>
                    (<?php echo $userRole; ?>)
                </div>
            </div>
            
            <div class="actions">
                <a href="<?php echo $_SESSION['role']; ?>/dashboard.php" class="btn btn-primary">
                    🏠 Go to My Dashboard
                </a>
                <a href="logout.php" class="btn btn-secondary">
                    🚪 Logout
                </a>
            </div>
            
            <div class="help-text">
                <p><strong>Why am I seeing this?</strong></p>
                <p>This page requires different permissions than your current account has.</p>
                <p>If you believe this is an error, please contact your system administrator.</p>
            </div>
        </div>
        
        <div class="error-footer">
            &copy; <?php echo date('Y'); ?> <?php echo SITE_NAME; ?>. All rights reserved.
        </div>
    </div>
</body>
</html>