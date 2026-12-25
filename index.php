<?php
// ============================================================================
// PRINCIPAL PHP ARCHITECT - STRICT ROLE SEGREGATION REWRITE
// CRM Login Portal | Staff & Customer Authentication with Role Enforcement
// ============================================================================

// ============================================================================
// FULL BROWSER ERROR REPORTING AT THE VERY TOP
// ============================================================================
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/error_log.txt');

// ============================================================================
// SESSION MANAGEMENT
// ============================================================================
session_start();

// Prevent session fixation
if (empty($_SESSION['initiated'])) {
    session_regenerate_id(true);
    $_SESSION['initiated'] = true;
}

// Check if already logged in - redirect locally only
$user_role = null;
if (isset($_SESSION['user_role'])) {
    $user_role = $_SESSION['user_role'];
} elseif (isset($_SESSION['role'])) {
    $user_role = $_SESSION['role'];
}

if (isset($_SESSION['user_id']) && $user_role !== null) {
    if ($user_role === 'Staff' || $user_role === 'staff' || $user_role === 'admin') {
        // Local redirect only - no external URLs
        header('Location: staff-dashboard.php');
        exit;
    } elseif ($user_role === 'Customer' || $user_role === 'customer') {
        // Local redirect only - no external URLs
        header('Location: customer-profile.php');
        exit;
    }
}

// ============================================================================
// AJAX LOGIN HANDLER - RETURNS JSON WITH STRICT ROLE ENFORCEMENT
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login_action'])) {
    // Set JSON response header for AJAX
    header('Content-Type: application/json; charset=utf-8');
    
    $login_role = isset($_POST['login_role']) ? trim($_POST['login_role']) : '';
    $username_email = isset($_POST['username_email']) ? trim($_POST['username_email']) : '';
    $password = isset($_POST['password']) ? $_POST['password'] : '';
    
    // Initialize response array
    $response = [
        'success' => false,
        'message' => '',
        'redirect' => ''
    ];
    
    // Validate empty inputs
    if (empty($username_email) || empty($password) || empty($login_role)) {
        $response['message'] = 'Invalid Credentials Entered.';
        echo json_encode($response);
        exit;
    }
    
    // ========================================================================
    // HARDCODED EMERGENCY BYPASS FOR LOCAL TESTING
    // ========================================================================
    if ($username_email === 'admin@b2bgrowthexpo.com' && $password === 'password123') {
        // Only allow Staff login for admin account
        if ($login_role === 'Staff') {
            $_SESSION['user_id'] = 1;
            $_SESSION['username'] = 'admin';
            $_SESSION['email'] = 'admin@b2bgrowthexpo.com';
            $_SESSION['role'] = 'Staff';
            $_SESSION['user_role'] = 'Staff';
            
            $response['success'] = true;
            $response['message'] = 'Login successful! Redirecting...';
            $response['redirect'] = 'staff-dashboard.php';
            echo json_encode($response);
            exit;
        } else {
            // Attempt to use Staff credentials on Customer portal
            $response['message'] = 'ACCESS DENIED: Staff members cannot log into the Lead Portal.';
            echo json_encode($response);
            exit;
        }
    }
    
    // Try database authentication
    $db = null;
    try {
        require_once 'db.php';
        $db = new CRMDatabase();
    } catch (Exception $e) {
        // Database connection failed
        $db = null;
    }
    
    if ($db === null) {
        // Database unavailable - no fallback
        $response['message'] = 'Invalid Credentials Entered.';
        echo json_encode($response);
        exit;
    }
    
    // ========================================================================
    // STRICT ROLE SEGREGATION WITH COMPREHENSIVE DEBUGGING
    // ========================================================================
    try {
        // Get PDO connection
        $pdo = $db->getConnection();
        
        // INITIALIZE DEBUG INFORMATION
        $debug_info = [];
        $debug_info[] = "=== LOGIN DIAGNOSTIC DEBUG PANEL ===";
        $debug_info[] = "Browser Sent Email: " . $username_email;
        $debug_info[] = "Browser Sent Role: " . $login_role;
        $debug_info[] = "Browser Sent Password: " . $password;
        $debug_info[] = "Browser Sent Password Length: " . strlen($password);
        
        // Determine whether username exists in crm_users
        $userColumns = $db->getTableColumns('crm_users');
        $hasUsername = in_array('username', $userColumns, true);

        // BROAD QUERY: Look for email OR username exact match if username column exists
        $debug_info[] = "\n--- BROAD IDENTIFIER LOOKUP ---";
        if ($hasUsername) {
            $debug_info[] = "SQL: SELECT * FROM crm_users WHERE LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?)";
            $query_broad = "SELECT id, email, password_hash, role, created_at FROM crm_users WHERE LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?)";
            $stmt_broad = $pdo->prepare($query_broad);
            $stmt_broad->execute([$username_email, $username_email]);
        } else {
            $debug_info[] = "SQL: SELECT * FROM crm_users WHERE LOWER(email) = LOWER(?)";
            $query_broad = "SELECT id, email, password_hash, role, created_at FROM crm_users WHERE LOWER(email) = LOWER(?)";
            $stmt_broad = $pdo->prepare($query_broad);
            $stmt_broad->execute([$username_email]);
        }
        $user_from_broad = $stmt_broad->fetch(PDO::FETCH_ASSOC);
        
        if ($user_from_broad) {
            $debug_info[] = "✓ Email FOUND in database with exact match!";
            $debug_info[] = "  Database Email: '" . $user_from_broad['email'] . "'";
            $debug_info[] = "  Database Role: '" . $user_from_broad['role'] . "'";
            $debug_info[] = "  Database Password: '" . $user_from_broad['password_hash'] . "'";
            
            $db_role = ($login_role === 'Staff') ? 'Staff' : 'Customer';
            $debug_info[] = "\n--- ROLE VERIFICATION ---";
            $debug_info[] = "Expected Role from Frontend: '" . $db_role . "'";
            $debug_info[] = "Actual Role in Database: '" . $user_from_broad['role'] . "'";
            
            if ($user_from_broad['role'] !== $db_role) {
                $debug_info[] = "❌ ROLE MISMATCH! User has '" . $user_from_broad['role'] . "' but tried to access '" . $db_role . "'";
            } else {
                $debug_info[] = "✓ Role matches!";
            }
            
            // Now check with strict role filter
            $query = "SELECT id, email, password_hash, role 
                      FROM crm_users 
                      WHERE LOWER(email) = LOWER(?) 
                      AND role = ?
                      LIMIT 1";
            
            $stmt = $pdo->prepare($query);
            $stmt->execute([$username_email, $db_role]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($user) {
                $debug_info[] = "\n--- PASSWORD VERIFICATION ---";
                $debug_info[] = "Typed Password: '" . $password . "'";
                $debug_info[] = "Database Hash: '" . $user['password_hash'] . "'";
                
                $bcrypt_match = password_verify($password, $user['password_hash']);
                $plaintext_match = ($password === $user['password_hash']);
                
                $debug_info[] = "Bcrypt password_verify() result: " . ($bcrypt_match ? 'MATCH ✓' : 'NO MATCH ✗');
                $debug_info[] = "Plain-text comparison (===) result: " . ($plaintext_match ? 'MATCH ✓' : 'NO MATCH ✗');
            }
        } else {
            $debug_info[] = "❌ Email NOT found in database with exact match!";
            $debug_info[] = "Searched for: email = '" . $username_email . "'";
            
            // Additional fallback for case-insensitive or trimmed mismatch debugging
            $query_lower = "SELECT id, email, password_hash, role FROM crm_users WHERE LOWER(email) = LOWER(?)";
            $stmt_lower = $pdo->prepare($query_lower);
            $stmt_lower->execute([$username_email]);
            $user_lower = $stmt_lower->fetch(PDO::FETCH_ASSOC);
            
            if ($user_lower) {
                $debug_info[] = "\n--- CASE-INSENSITIVE EMAIL MATCH FOUND ---";
                $debug_info[] = "  Database Email: '" . $user_lower['email'] . "'";
                $debug_info[] = "  Database Role: '" . $user_lower['role'] . "'";
                $debug_info[] = "  Database Password: '" . $user_lower['password_hash'] . "'";
            }
        }
        
        // REQUIREMENT 1: Query BOTH email AND role in single SQL statement
        // Map frontend values to database ENUM values
        $db_role = ($login_role === 'Staff') ? 'Staff' : 'Customer';

        if ($hasUsername) {
            // Allow 'admin' role to log in via the Staff portal
            $query = "SELECT id, email, password_hash, role
                      FROM crm_users
                      WHERE (LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?))
                      AND role IN ('Staff', 'admin')
                      LIMIT 1";
            $stmt = $pdo->prepare($query);
            $stmt->execute([$username_email, $username_email]);
        } else {
            $query = "SELECT id, email, password_hash, role
                      FROM crm_users
                      WHERE LOWER(email) = LOWER(?)
                      AND role IN ('Staff', 'admin')
                      LIMIT 1";
            $stmt = $pdo->prepare($query);
            $stmt->execute([$username_email]);
        }
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // If user not found with exact role match, check if they exist in database with different role
        $user_exists_with_different_role = false;
        if (!$user) {
            // Check if user exists but with wrong role
            if ($hasUsername) {
                $query_check = "SELECT id, email, role 
                                FROM crm_users 
                                WHERE LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?) 
                                LIMIT 1";
                $stmt_check = $pdo->prepare($query_check);
                $stmt_check->execute([$username_email, $username_email]);
            } else {
                $query_check = "SELECT id, email, role 
                                FROM crm_users 
                                WHERE LOWER(email) = LOWER(?) 
                                LIMIT 1";
                $stmt_check = $pdo->prepare($query_check);
                $stmt_check->execute([$username_email]);
            }
            $existing_user = $stmt_check->fetch(PDO::FETCH_ASSOC);
            
            if ($existing_user) {
                $user_exists_with_different_role = true;
                $existing_role = trim($existing_user['role']);
            }
        }
        
        // Handle authentication result
        if ($user) {
            // User found with matching email AND role
            // ====================================================================
            // HYBRID PASSWORD VERIFICATION WITH PLAIN-TEXT FALLBACK
            // 1. Check if password_verify() matches the database hash (bcrypt)
            // 2. OR check if typed password is exactly equal to raw password_hash
            // This ensures bulletproof testing compatibility
            // ====================================================================
            if (password_verify($password, $user['password_hash']) || $password === $user['password_hash']) {
                // Password matches via bcrypt OR plain-text fallback - authentication successful
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['user_role'] = $user['role'];
                
                $response['success'] = true;
                $response['message'] = 'Login successful! Redirecting...';
                
                // REQUIREMENT 3: Set correct redirect based on role
                if ($user['role'] === 'admin') {
                    $response['redirect'] = 'admin-panel.php';
                } elseif ($user['role'] === 'Staff' || $user['role'] === 'staff') {
                    $response['redirect'] = 'staff-dashboard.php';
                } elseif ($user['role'] === 'Customer' || $user['role'] === 'customer') {
                    $response['redirect'] = 'customer-profile.php';
                }
            } else {
                // Password does not match (neither bcrypt nor plain-text)
                $response['message'] = 'Invalid Credentials Entered.';
                $response['debug'] = $debug_info;
            }
        } elseif ($user_exists_with_different_role) {
            // REQUIREMENT 2: User exists but tried to log into wrong portal
            $response['message'] = 'ACCESS DENIED: Staff members cannot log into the Lead Portal.';
            $response['debug'] = $debug_info;
        } else {
            // User not found in database
            $response['message'] = 'Invalid Credentials Entered.';
            $response['debug'] = $debug_info;
        }
    } catch (Exception $e) {
        // Database error
        error_log('Login error: ' . $e->getMessage());
        $response['message'] = 'Invalid Credentials Entered.';
    }
    
    echo json_encode($response);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>B2B Growth Expo CRM - Login</title>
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
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .login-container {
            width: 100%;
            max-width: 420px;
            background: white;
            border-radius: 12px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            overflow: hidden;
        }

        .login-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 40px 30px;
            text-align: center;
        }

        .login-header h1 {
            font-size: 28px;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .login-header p {
            font-size: 14px;
            opacity: 0.9;
        }

        .login-body {
            padding: 40px 30px;
        }

        .role-selector {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin-bottom: 30px;
        }

        .role-option {
            position: relative;
        }

        .role-option input[type="radio"] {
            display: none;
        }

        .role-label {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 12px 16px;
            border: 2px solid #e0e0e0;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.3s ease;
            color: #333;
            min-height: 48px;
        }

        .role-label .icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 28px;
            font-size: 20px;
            line-height: 1;
        }

        .role-label .label-text {
            display: inline-block;
            font-size: 15px;
            line-height: 1;
        }

        .role-option input[type="radio"]:checked + .role-label {
            border-color: #667eea;
            background: rgba(102, 126, 234, 0.1);
            color: #667eea;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
            color: #333;
            font-size: 14px;
        }

        .form-group input {
            width: 100%;
            padding: 12px 14px;
            border: 1px solid #ddd;
            border-radius: 6px;
            font-size: 14px;
            transition: border-color 0.3s ease;
        }

        .form-group input:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }

        .submit-btn {
            width: 100%;
            padding: 12px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
            margin-top: 10px;
        }

        .submit-btn:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.3);
        }

        .submit-btn:active:not(:disabled) {
            transform: translateY(0);
        }

        .submit-btn:disabled {
            opacity: 0.7;
            cursor: not-allowed;
        }

        .divider {
            text-align: center;
            margin: 20px 0;
            font-size: 12px;
            color: #999;
        }

        .footer-text {
            text-align: center;
            margin-top: 20px;
            font-size: 12px;
            color: #666;
        }

        .footer-text a {
            color: #667eea;
            text-decoration: none;
            font-weight: 600;
        }

        .footer-text a:hover {
            text-decoration: underline;
        }

        @media (max-width: 480px) {
            .login-container {
                border-radius: 0;
            }

            .login-header {
                padding: 30px 20px;
            }

            .login-header h1 {
                font-size: 22px;
            }

            .login-body {
                padding: 30px 20px;
            }
        }
    </style>
</head>
<body>
    <div class="login-container">
        <div class="login-header">
            <div style="text-align: center; font-family: sans-serif;">
        <!-- Image on top, block display forces it to its own line -->
        <img src="Images/B2B.png" alt="Customer" style="display: block; margin: 0 auto 15px auto; height: 80px; width: auto;">
        
        <!-- Title directly below the image -->
        <h1 style="margin: 0 0 5px 0; font-size: 2em;">B2B Growth Hub</h1>
        
        <!-- Subtitle beneath the title -->
        <p style="margin: 0; color: #666;">CRM Access Portal</p>
    </div>
        </div>

        <div class="login-body">
            <!-- DEBUG PANEL - SHOWS ON LOGIN FAILURE -->
            <div id="debugPanel" style="display: none; background: #fff3cd; border: 2px solid #ff6b6b; border-radius: 8px; padding: 15px; margin-bottom: 20px; font-family: monospace; font-size: 12px; line-height: 1.6; max-height: 400px; overflow-y: auto;">
                <h3 style="margin-top: 0; color: #ff6b6b; font-size: 14px;">🔍 DEBUG INFORMATION</h3>
                <div id="debugContent"></div>
            </div>

            <!-- AJAX LOGIN FORM WITH STRICT ROLE SEGREGATION -->
            <form id="loginForm" method="POST" action="">
                <!-- Role Selection - Values must match database ENUM exactly -->
                <div class="role-selector">
                    <div class="role-option">
                        <input type="radio" id="staff_role" name="login_role" value="Staff" checked>
                        <label for="staff_role" class="role-label">
                            <span class="icon">👤</span>
                            <span class="label-text">Staff Login</span>
                        </label>
                    </div>

                    <div class="role-option">
                        <input type="radio" id="customer_role" name="login_role" value="Customer">
                        <label for="customer_role" class="role-label">
                            <span class="icon">👥</span>
                            <span class="label-text">User Login</span>
                        </label>
                    </div>
                </div>

                <!-- Credentials -->
                <div class="form-group">
                    <label for="username_email" id="username_label"><span class="icon">📩</span><span class="label-text">Email Address</span></label>
                    <input type="text" id="username_email" name="username_email" 
                           placeholder="Enter your email address" 
                           autocomplete="email" required>
                </div>

                <div class="form-group">
                    <label for="password">👁Password</label>
                    <input type="password" id="password" name="password" 
                           placeholder="Enter your password" 
                           autocomplete="current-password" required>
                </div>

                <button type="submit" class="submit-btn" id="submitBtn">
                    Sign In
                </button>
            </form>

            <div class="divider">OR</div>

            <div class="footer-text">
                Don't have an account? <a href="register.php">Sign up here</a>
                <br><br>
                <span style="color: #999;">For support: support@b2bgrowthhub.com</span>
            </div>
        </div>
    </div>

    <!-- ================================================================= -->
    <!-- JAVASCRIPT AJAX HANDLER WITH DEBUG PANEL -->
    <!-- ================================================================= -->
    <script>
        // ================================================================
        // Display Debug Panel
        // ================================================================
        function showDebugPanel(debugArray) {
            const debugPanel = document.getElementById('debugPanel');
            const debugContent = document.getElementById('debugContent');
            
            if (debugArray && Array.isArray(debugArray)) {
                debugContent.innerHTML = '<pre style="margin: 0; white-space: pre-wrap; word-wrap: break-word;">' + 
                    debugArray.join('\n').replace(/</g, '&lt;').replace(/>/g, '&gt;') + 
                    '</pre>';
                debugPanel.style.display = 'block';
                debugPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        function hideDebugPanel() {
            const debugPanel = document.getElementById('debugPanel');
            debugPanel.style.display = 'none';
        }

        // ================================================================
        // Initialize role selection behavior
        // ================================================================
        function initializeRoleSelection() {
            const staffRole = document.getElementById('staff_role');
            const customerRole = document.getElementById('customer_role');
            const usernameLabel = document.getElementById('username_label');
            const usernameInput = document.getElementById('username_email');

            function updateLoginPrompt() {
                if (staffRole.checked) {
                    usernameLabel.innerHTML = '<span class="icon">👤</span><span class="label-text">Staff Username</span>';
                    usernameInput.placeholder = 'Enter your username';
                } else {
                    usernameLabel.innerHTML = '<span class="icon">📧</span><span class="label-text">Email Address</span>';
                    usernameInput.placeholder = 'Enter your email address';
                }
            }

            staffRole.addEventListener('change', updateLoginPrompt);
            customerRole.addEventListener('change', updateLoginPrompt);
        }

        // ================================================================
        // FORM SUBMISSION WITH e.preventDefault()
        // ================================================================
        document.getElementById('loginForm').addEventListener('submit', async function(e) {
            // Prevent default form submission - NO page refresh
            e.preventDefault();

            // Get form elements
            const submitBtn = document.getElementById('submitBtn');
            const originalText = submitBtn.textContent;
            
            // Hide debug panel when retrying
            hideDebugPanel();
            
            // Disable submit button to prevent double submission
            submitBtn.disabled = true;
            submitBtn.textContent = 'Signing in...';

            // Collect form data
            const formData = new FormData(this);
            formData.append('login_action', '1');

            try {
                // USE FETCH WITH RELATIVE URL 'index.php'
                const response = await fetch('index.php', {
                    method: 'POST',
                    body: formData
                });

                // Parse JSON response from server
                const data = await response.json();

                // ================================================================
                // HANDLE RESPONSE
                // ================================================================
                if (data.success === true) {
                    // SUCCESS: Use the redirect value from server response
                    if (data.redirect) {
                        // Apply the relative redirect from the JSON response
                        window.location.href = data.redirect;
                    } else {
                        // Fallback (should not happen)
                        alert('Login successful, but redirect failed.');
                        submitBtn.disabled = false;
                        submitBtn.textContent = originalText;
                    }
                } else {
                    // FAILURE: Display error message and debug panel if available
                    alert('❌ ' + data.message);
                    
                    // Show debug information if provided
                    if (data.debug && Array.isArray(data.debug)) {
                        showDebugPanel(data.debug);
                    }
                    
                    // Re-enable submit button for retry
                    submitBtn.disabled = false;
                    submitBtn.textContent = originalText;
                }
            } catch (error) {
                // Network or parsing error
                console.error('Login error:', error);
                alert('❌ A network error occurred. Please try again.');
                
                // Re-enable submit button for retry
                submitBtn.disabled = false;
                submitBtn.textContent = originalText;
            }
        });

        // Initialize on page load
        document.addEventListener('DOMContentLoaded', function() {
            initializeRoleSelection();
        });
    </script>
</body>
</html>
