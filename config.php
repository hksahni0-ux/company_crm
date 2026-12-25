<?php
/**
 * CRM Configuration File
 * Centralized settings for all CRM files
 * For: B2B Growth Expo CRM System
 */

// ==================== DATABASE CONFIGURATION ====================
// Local XAMPP / development defaults
// If you are using local MySQL with XAMPP, use 127.0.0.1, root and an empty password.
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'company_crm');
define('DB_USER', 'root');
define('DB_PASS', '');

define('DB_PORT', 3306);

// ==================== ENVIRONMENT DETECTOR & APPLICATION CONFIGURATION ====================
$httpHost = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
$serverAddr = isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : '';
if ($httpHost === 'localhost' || $serverAddr === '127.0.0.1' || $serverAddr === '::1' || $httpHost === '') {
    // LOCAL DEVELOPMENT SETTINGS
    define('APP_ENV', 'development');
    define('SITE_URL', 'http://localhost/company_crm'); // Points cleanly to your local folder
    define('CRM_URL', SITE_URL);
} else {
    // LIVE PRODUCTION SETTINGS
    define('APP_ENV', 'production');
    define('SITE_URL', 'https://b2bgrowthexpo.com');
    define('CRM_URL', SITE_URL . '/crm');
}

define('APP_NAME', 'B2B Growth Expo CRM');
define('APP_VERSION', '1.0.0');

// ==================== SECURITY CONFIGURATION ====================
define('WEBHOOK_SECRET', 'REMOVED_SEE_ARCHIVE_KEEP');
define('SESSION_TIMEOUT', 3600); // 1 hour in seconds
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_ATTEMPT_TIMEOUT', 900); // 15 minutes
define('ENABLE_CSRF_PROTECTION', true);

// ==================== EMAIL CONFIGURATION ====================
define('MAIL_FROM_EMAIL', 'noreply@b2bgrowthexpo.com');
define('MAIL_FROM_NAME', 'B2B Growth Expo CRM');
define('MAIL_REPLY_TO', 'support@b2bgrowthhub.com');
define('STAFF_NOTIFICATION_EMAIL', 'team@b2bgrowthexpo.com');
define('ADMIN_EMAIL', 'admin@b2bgrowthexpo.com');

// Enable or disable automated emails
define('ENABLE_WELCOME_EMAIL', true);
define('ENABLE_NOTIFICATION_EMAILS', true);
define('ENABLE_STATUS_EMAILS', true);

// ==================== FEATURE FLAGS ====================
define('ENABLE_CUSTOMER_PORTAL', true);
define('ENABLE_PHOTO_UPLOAD', true);
define('ENABLE_PROFILE_PICTURE', true);
define('MAX_UPLOAD_SIZE_MB', 10);
define('ALLOWED_UPLOAD_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'pdf']);

// ==================== PAGINATION ====================
define('PAGINATION_LIMIT', 50);
define('DEFAULT_PAGE', 1);

// ==================== TIMEZONE ====================
date_default_timezone_set('UTC'); // Change to your timezone, e.g., 'America/New_York'

// Event date used for Event Progress KPI (YYYY-MM-DD). Update as needed.
if (!defined('EVENT_DATE')) {
    define('EVENT_DATE', '2026-12-01');
}

// ==================== ERROR HANDLING ====================
if (APP_ENV === 'development') {
    ini_set('display_errors', 1);
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', 0);
    error_reporting(E_ALL);
}

// ==================== LOGGING ====================
define('LOG_FILE', dirname(__FILE__) . '/logs/crm.log');
define('LOG_ERRORS', true);
define('LOG_QUERIES', APP_ENV === 'development');

// Create logs directory if it doesn't exist
if (!is_dir(dirname(LOG_FILE))) {
    mkdir(dirname(LOG_FILE), 0755, true);
}

// ==================== HELPER FUNCTIONS ====================

/**
 * Log messages to file
 */
function writeLog($message, $type = 'INFO') {
    if (!LOG_ERRORS) return;
    
    $timestamp = date('Y-m-d H:i:s');
    $log_message = "[{$timestamp}] [{$type}] {$message}\n";
    
    error_log($log_message, 3, LOG_FILE);
}

/**
 * Redirect safely
 */
function redirect($url) {
    if (headers_sent()) {
        echo '<script>window.location="' . htmlspecialchars($url) . '";</script>';
    } else {
        header('Location: ' . $url);
    }
    exit;
}

/**
 * Sanitize input
 */
function sanitize($input) {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

/**
 * Validate email format
 */
function isValidEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Generate CSRF token
 */
function generateCSRFToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verify CSRF token
 */
function verifyCSRFToken($token) {
    if (!ENABLE_CSRF_PROTECTION) return true;
    
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Check if user is logged in
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']) && isset($_SESSION['role']);
}

/**
 * Check user role
 */
function hasRole($role) {
    return isset($_SESSION['role']) && $_SESSION['role'] === $role;
}

/**
 * Get current user ID
 */
function getCurrentUserId() {
    return $_SESSION['user_id'] ?? null;
}

/**
 * Get current user role
 */
function getCurrentUserRole() {
    return $_SESSION['role'] ?? null;
}

/**
 * Require login
 */
function requireLogin() {
    if (!isLoggedIn()) {
        redirect(CRM_URL . '/index.php');
    }
}

/**
 * Require specific role
 */
function requireRole($required_role) {
    requireLogin();
    
    if (!hasRole($required_role)) {
        http_response_code(403);
        die('Access denied. Required role: ' . $required_role);
    }
}

/**
 * Format date for display
 */
function formatDate($date, $format = 'Y-m-d H:i') {
    if (empty($date)) return '-';
    return date($format, strtotime($date));
}

/**
 * Get color name from hex or label
 */
function getStatusColorLabel($color) {
    $colors = [
        'default' => '⚪ Fresh',
        'yellow' => '🟡 Discussion in Progress',
        'light_green' => '🟢 Quotation Sent',
        'dark_green' => '🟢 Deal Confirmed',
        'red' => '🔴 Not Interested',
        'grey' => '⚪ Duplicate Entry'
    ];
    
    return $colors[$color] ?? $color;
}

/**
 * Convert phone number format
 */
function formatPhoneNumber($phone) {
    // Remove all non-digits except leading +
    $phone = preg_replace('/[^\d+\-\s()]/', '', $phone);
    return $phone;
}

/**
 * Truncate text
 */
function truncateText($text, $length = 100, $suffix = '...') {
    if (strlen($text) <= $length) return $text;
    return substr($text, 0, $length) . $suffix;
}

/**
 * Convert array to CSV
 */
function arrayToCSV($data) {
    if (!is_array($data)) return '';
    
    $output = fopen('php://memory', 'w');
    fputcsv($output, $data);
    rewind($output);
    $csv = stream_get_contents($output);
    fclose($output);
    
    return trim($csv);
}

/**
 * Check if request is AJAX
 */
function isAJAX() {
    return !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && 
           strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
}

/**
 * Get client IP address
 */
function getClientIP() {
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        $ip = $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
    } else {
        $ip = $_SERVER['REMOTE_ADDR'];
    }
    
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'UNKNOWN';
}

// End of configuration file
// Optional ordered sheet tab list for the sidebar navigation.
// Populate this with the exact sheet/tab names (in order) from your reference
// Google Sheet. The first item can be 'Home', and the remaining items should
// be the sheet tab names from the spreadsheet.
$GOOGLE_SHEET_TABS = [
    'Home',
    'Information',
    'Visitors',
    'Past Exhibitors',
    'Exhibitors',
    'Speakers',
    'Partners and Suppliers',
];

// ==================== GOOGLE API CONFIGURATION ====================
// To enable real-time sheet stats based on cell background colors,
// set your Google Sheets API key here or in an environment-specific config.
// Create an API key via Google Cloud Console and restrict it to the Sheets API.
if (!defined('GOOGLE_API_KEY')) {
    define('GOOGLE_API_KEY', ''); // <-- Set your API key here
}

// ==================== ENCRYPTION ====================
// Used to encrypt/decrypt SMTP and IMAP passwords stored in crm_users.mail_settings.
// Generate a strong random value: php -r "echo bin2hex(random_bytes(32));"
define('APP_ENCRYPTION_KEY', 'change_this_to_a_random_64char_hex_string_before_production_use!');

// ==================== MESSAGING CONFIGURATION ====================
// Leave empty strings = log-only mode (messages saved to CRM but not transmitted)

// --- Twilio (WhatsApp + SMS) ---
// Sign up at https://www.twilio.com — Account SID and Auth Token in Console Dashboard
define('TWILIO_ACCOUNT_SID',   '');  // e.g. 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'
define('TWILIO_AUTH_TOKEN',    '');  // Twilio console > Auth Token (keep secret)
define('TWILIO_WHATSAPP_FROM', '');  // Twilio sandbox: '+14155238886' | Production: your verified WA business number
define('TWILIO_SMS_FROM',      '');  // Purchased Twilio UK number, e.g. '+441234567890'

// --- cPanel SMTP (outbound email via PHPMailer) ---
// Use the mail account from your hosting control panel (e.g. noreply@b2bgrowthexpo.com)
define('SMTP_HOST',     '');         // e.g. 'mail.b2bgrowthexpo.com'
define('SMTP_PORT',     465);        // 465 = SMTPS/SSL | 587 = STARTTLS
define('SMTP_USERNAME', '');         // Full mailbox address
define('SMTP_PASSWORD', '');         // Mailbox password

// --- Inbound Webhook Security ---
// Generate any random string and paste it here AND in your Twilio webhook URL as ?token=
// Twilio console > Phone Numbers > your number > "A message comes in" webhook URL:
//   https://yourdomain.com/company_crm/twilio-webhook.php?token=<this value>
define('TWILIO_WEBHOOK_TOKEN', '');

?>
