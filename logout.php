<?php
/**
 * Logout Handler
 * Securely terminate session and redirect to login
 */

session_start();

require_once 'config.php';

// Destroy session
session_unset();
session_destroy();

// Clear session cookie
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

// Always redirect back to the local CRM login page after logout
header('Location: index.php');
exit();
?>
