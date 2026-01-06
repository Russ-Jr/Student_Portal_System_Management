<?php
require_once 'config.php';
startSecureSession();

if (isLoggedIn()) {
    logAction('User Logout', 'users', $_SESSION['user_id']);
    
    // Destroy session
    session_unset();
    session_destroy();
}

header('Location: index.php?logout=1');
exit();
?>