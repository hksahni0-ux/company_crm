<?php
/**
 * B2B Growth Expo - Customer Profile Portal
 * Comprehensive customer profile management with SumUp billing, badge generation, and role-based automation
 * Principal Full-Stack PHP Implementation - Local Testing
 */

session_start();

require_once 'config.php';
require_once 'db.php';

// ==================== SECURITY LAYER - STRICT ROLE ENFORCEMENT ====================
// Check if session is active and role is 'Customer' or a staff viewing a read-only lead profile
// Use only relative paths - NO absolute URLs or constants
$user_role = null;
if (isset($_SESSION['user_role'])) {
    $user_role = $_SESSION['user_role'];
} elseif (isset($_SESSION['role'])) {
    $user_role = $_SESSION['role'];
}

$is_read_only_view = false;
$staff_view_email = null;
if (($user_role === 'Staff' || $user_role === 'staff' || $user_role === 'admin') && isset($_GET['view_lead'])) {
    $requested_email = filter_var($_GET['view_lead'], FILTER_VALIDATE_EMAIL);
    if ($requested_email) {
        $is_read_only_view = true;
        $staff_view_email = $requested_email;
    }
}

if (!isset($_SESSION['user_id']) || $user_role === null) {
    // Session not active - redirect to login
    header('Location: index.php');
    exit;
}

if ($is_read_only_view) {
    if (!$staff_view_email) {
        header('Location: index.php');
        exit;
    }
} elseif ($user_role !== 'Customer' && $user_role !== 'customer') {
    // User is not a Customer and not in a permitted staff read-only view
    header('Location: index.php');
    exit;
}

$current_email = $is_read_only_view ? $staff_view_email : ($_SESSION['email'] ?? null);
$db = new CRMDatabase();

if (!$current_email) {
    // No email in session - redirect to login
    header('Location: index.php');
    exit;
}

// ==================== FETCH CUSTOMER DATA ====================
$customer_data = $db->getLeadByEmail($current_email);

if (!$customer_data) {
    die('Customer record not found. Please contact support.');
}

// ==================== EXTRACT CUSTOMER DATA ====================
$first_name = htmlspecialchars($customer_data['first_name'] ?? '');
$last_name = htmlspecialchars($customer_data['last_name'] ?? '');
$company_name = htmlspecialchars($customer_data['company_name'] ?? '');
$designation = htmlspecialchars($customer_data['designation'] ?? '');
$show_location = htmlspecialchars($customer_data['show_name'] ?? $customer_data['show_status'] ?? '');
$interested_in_raw = $customer_data['interested_in'] ?? '';
$interested_in = htmlspecialchars($interested_in_raw);
$mobile = htmlspecialchars($customer_data['mobile'] ?? '');
$personal_linkedin = htmlspecialchars($customer_data['personal_linkedin'] ?? $customer_data['personal_linkedin_page'] ?? '');
$company_linkedin = htmlspecialchars($customer_data['company_linkedin'] ?? $customer_data['company_linkedin_page'] ?? '');
$role_type = htmlspecialchars($customer_data['interested_in'] ?? '');
$sumup_link = $customer_data['sumup_custom_link'] ?? null;
$payment_status = htmlspecialchars($customer_data['payment_status'] ?? '');
$profile_pic = $customer_data['profile_pic_url'] ?? $customer_data['profile_pic'] ?? null;

$crm_extra_data = [];
if (!empty($customer_data['every_catch_crm'])) {
    $decoded_extra = json_decode($customer_data['every_catch_crm'], true);
    if (is_array($decoded_extra)) {
        $crm_extra_data = $decoded_extra;
    }
}

function leadValue($key, $default = '') {
    global $customer_data, $crm_extra_data;

    if (preg_match('/_location_interest$/', $key)) {
        $value = $customer_data['show_name'] ?? $customer_data['show_status'] ?? ($crm_extra_data[$key] ?? $default);
    } else {
        $value = $customer_data[$key] ?? ($crm_extra_data[$key] ?? $default);
    }

    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function leadSelected($key, $value) {
    global $customer_data, $crm_extra_data;

    if (preg_match('/_location_interest$/', $key)) {
        $actual = $customer_data['show_name'] ?? $customer_data['show_status'] ?? ($crm_extra_data[$key] ?? null);
    } else {
        $actual = $customer_data[$key] ?? ($crm_extra_data[$key] ?? null);
    }

    return trim((string)$actual) === trim((string)$value) ? 'selected' : '';
}

function leadRadioChecked($key, $value) {
    global $customer_data, $crm_extra_data;
    $actual = $customer_data[$key] ?? ($crm_extra_data[$key] ?? null);
    return trim((string)$actual) === trim((string)$value) ? 'checked' : '';
}

function leadCheckboxChecked($key, $value) {
    global $customer_data, $crm_extra_data;
    $actual = $customer_data[$key] ?? ($crm_extra_data[$key] ?? null);
    if (is_array($actual)) {
        return in_array($value, $actual, true) ? 'checked' : '';
    }
    if (is_string($actual)) {
        $parts = array_map('trim', explode(',', $actual));
        return in_array($value, $parts, true) ? 'checked' : '';
    }
    return '';
}

function sanitizeInput($input) {
    if (is_array($input)) {
        return array_map('sanitizeInput', $input);
    }
    return sanitize($input);
}

function splitFullName($fullName) {
    $fullName = trim($fullName);
    if ($fullName === '') {
        return ['', ''];
    }
    $parts = preg_split('/\s+/', $fullName);
    $first_name = array_shift($parts);
    $last_name = implode(' ', $parts);
    return [$first_name, $last_name];
}

// ==================== LOCATION URL MAPPING ====================
$location_packages = [
    'Basingstoke'   => 'https://b2bgrowthexpo.com/basingstoke-stand-packages/',
    'Birmingham'    => 'https://b2bgrowthexpo.com/birmingham-stand-packages/',
    'Bournemouth'   => 'https://b2bgrowthexpo.com/bournemouth-stand-packages/',
    'Cardiff'       => 'https://b2bgrowthexpo.com/cardiff-stand-packages/',
    'Dubai'         => 'https://b2bgrowthexpo.com/dubai-stand-packages/',
    'Edinburgh'     => 'https://b2bgrowthexpo.com/edinburgh-stand-packages/',
    'London'        => 'https://b2bgrowthexpo.com/london-stand-packages/',
    'Manchester'    => 'https://b2bgrowthexpo.com/manchester-stand-packages/',
    'Milton Keynes' => 'https://b2bgrowthexpo.com/milton-keynes-stand-packages/',
    'Portsmouth'    => 'https://b2bgrowthexpo.com/portsmouth-stand-packages/',
    'Southampton'   => 'https://b2bgrowthexpo.com/southampton-stand-packages/'
];

$vip_delegate_links = [
    'Basingstoke' => '',
    'Birmingham' => 'https://www.eventbrite.com/e/1113497564189?aff=oddtdtcreator',
    'Bournemouth' => 'https://BU2026VisitorTicket.eventbrite.co.uk',
    'Cardiff' => 'https://Cardiff2026.eventbrite.co.uk',
    'Dubai' => '',
    'Edinburgh' => '',
    'London' => '',
    'Manchester' => '',
    'Milton Keynes' => 'https://MiltonKeynesExpo26VisitorsTicket.eventbrite.co.uk',
    'Portsmouth' => 'https://PortsmouthExpo2026VisitorsTicket.eventbrite.co.uk',
    'Southampton' => 'https://SOXPO26.eventbrite.co.uk'
];

$speaker_roles = [
    'Keynote Speaker',
    'Workshop Speaker',
    'Seminar Speaker',
    'Keynote Panelist'
];

$role_map = [
    'exhibitor' => 'Exhibitor',
    'speaker' => 'Speaker',
    'vip_delegate' => 'VIP Delegate',
    'pitch_investor' => 'Pitch Investor',
    'sponsor' => 'Sponsor',
    'partner' => 'Partner',
    'member' => 'Member',
    'other' => 'Other',
    'not_applicable' => 'Not Applicable'
];

$selected_billing_role = '';
$normalized_role = mb_strtolower(trim($customer_data['interested_in'] ?? ''));
if ($normalized_role === 'exhibitor') {
    $selected_billing_role = 'exhibitor';
} elseif (in_array(ucwords($normalized_role), $speaker_roles, true)) {
    $selected_billing_role = 'speaker';
} elseif ($normalized_role === 'keynote panelist') {
    $selected_billing_role = 'vip_delegate';
} elseif ($normalized_role === 'pitch investor' || $normalized_role === 'pitch invester') {
    $selected_billing_role = 'pitch_investor';
} elseif ($normalized_role === 'sponsor') {
    $selected_billing_role = 'sponsor';
} elseif ($normalized_role === 'partner') {
    $selected_billing_role = 'partner';
} elseif ($normalized_role === 'member') {
    $selected_billing_role = 'member';
} elseif (!empty($sumup_link)) {
    $selected_billing_role = 'other';
}

$selected_exhibitor_location = $customer_data['show_name'] ?? '';
$selected_vip_location = $customer_data['show_name'] ?? '';
$selected_speaker_type = ucwords($customer_data['interested_in'] ?? '');

// ==================== HANDLE AJAX REQUESTS ====================
if (isAJAX() && isset($_POST['action'])) {
    if ($is_read_only_view) {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Read-only staff view: changes are not allowed.']);
        exit;
    }
    handleAJAXRequest($_POST['action'], $current_email);
}

// ==================== HANDLE PROFILE PICTURE UPLOAD ====================
if ($is_read_only_view && $_SERVER['REQUEST_METHOD'] === 'POST') {
    die('Read-only staff view: updates are not allowed.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['profile_pic'])) {
    handleProfilePictureUpload($current_email);
}

// ==================== AJAX REQUEST HANDLER ====================
function handleAJAXRequest($action, $email) {
    global $db;
    header('Content-Type: application/json');
    
    switch ($action) {
        case 'update_profile':
            $existingLead = $db->getLeadByEmail($email);
            $existingExtra = [];
            if (!empty($existingLead['every_catch_crm'])) {
                $decoded_existing = json_decode($existingLead['every_catch_crm'], true);
                if (is_array($decoded_existing)) {
                    $existingExtra = $decoded_existing;
                }
            }

            $locations = [];
            if (isset($_POST['show_location'])) {
                if (is_array($_POST['show_location'])) {
                    foreach ($_POST['show_location'] as $loc) {
                        $clean = sanitize($loc);
                        if ($clean !== '') $locations[] = $clean;
                    }
                } else {
                    $single = sanitize($_POST['show_location']);
                    if ($single !== '') $locations[] = $single;
                }
            }

            $update_data = [];
            $generic_fields = [
                'first_name', 'last_name', 'company_name', 'designation',
                'mobile', 'personal_linkedin', 'company_linkedin', 'show_name'
            ];
            foreach ($generic_fields as $field) {
                if (isset($_POST[$field]) && trim($_POST[$field]) !== '') {
                    $update_data[$field] = sanitize($_POST[$field]);
                }
            }

            if (!empty($locations)) {
                $update_data['show_name'] = implode(', ', $locations);
            }

            $showNameProvided = false;
            if (isset($_POST['show_name']) && trim((string)$_POST['show_name']) !== '') {
                $update_data['show_name'] = sanitize($_POST['show_name']);
                $showNameProvided = true;
            }

            if (isset($_POST['interested_in']) && trim((string)$_POST['interested_in']) !== '') {
                $update_data['interested_in'] = sanitize($_POST['interested_in']);

                if (!$showNameProvided) {
                    $interestMap = [
                        'exhibitor' => 'exhibitor_location_interest',
                        'keynote speaker' => 'speaker_location_interest',
                        'seminar speaker' => 'seminar_speaker_location_interest',
                        'workshop speaker' => 'workshop_speaker_location_interest',
                        'keynote panelist' => 'panelist_location_interest',
                        'pitch investor' => 'investor_location_interest',
                        'partner' => 'sponsor_location_interest',
                        'sponsor' => 'sponsor_location_interest',
                        'member' => 'investor_location_interest'
                    ];

                    $selectedInterests = array_filter(array_map('trim', explode(',', strtolower($_POST['interested_in']))));
                    foreach ($selectedInterests as $interest) {
                        if (isset($interestMap[$interest]) && trim((string)($_POST[$interestMap[$interest]] ?? '')) !== '') {
                            $update_data['show_name'] = sanitize($_POST[$interestMap[$interest]]);
                            $showNameProvided = true;
                            break;
                        }
                    }
                }
            }

            $role_prefixes = [
                'exhibitor_', 'speaker_', 'seminar_speaker_', 'workshop_speaker_',
                'panelist_', 'investor_', 'partner_', 'member_', 'sponsor_'
            ];

            foreach ($role_prefixes as $prefix) {
                if (isset($_POST[$prefix . 'full_name']) && trim($_POST[$prefix . 'full_name']) !== '') {
                    list($fn, $ln) = splitFullName($_POST[$prefix . 'full_name']);
                    if ($fn !== '') {
                        $update_data['first_name'] = sanitize($fn);
                    }
                    if ($ln !== '') {
                        $update_data['last_name'] = sanitize($ln);
                    }
                }
                if (!empty($_POST[$prefix . 'first_name'])) {
                    $update_data['first_name'] = sanitize($_POST[$prefix . 'first_name']);
                }
                if (!empty($_POST[$prefix . 'last_name'])) {
                    $update_data['last_name'] = sanitize($_POST[$prefix . 'last_name']);
                }
                $phone_cc = sanitize($_POST[$prefix . 'phone_cc'] ?? '');
                $phone = sanitize($_POST[$prefix . 'phone'] ?? '');
                if ($phone !== '') {
                    $update_data['mobile'] = trim(($phone_cc !== '' ? $phone_cc . ' ' : '') . $phone);
                }
                if (!empty($_POST[$prefix . 'linkedin'])) {
                    $update_data['personal_linkedin'] = sanitize($_POST[$prefix . 'linkedin']);
                }
                if (!empty($_POST[$prefix . 'business_name'])) {
                    $update_data['company_name'] = sanitize($_POST[$prefix . 'business_name']);
                }
                if (!empty($_POST[$prefix . 'company_name'])) {
                    $update_data['company_name'] = sanitize($_POST[$prefix . 'company_name']);
                }
                if (!empty($_POST[$prefix . 'corporate_title'])) {
                    $update_data['designation'] = sanitize($_POST[$prefix . 'corporate_title']);
                }
                if (!empty($_POST[$prefix . 'job_title'])) {
                    $update_data['designation'] = sanitize($_POST[$prefix . 'job_title']);
                }
                if (!empty($_POST[$prefix . 'business_page'])) {
                    $update_data['company_linkedin'] = sanitize($_POST[$prefix . 'business_page']);
                }
            }

            foreach ($_POST as $field => $value) {
                if (preg_match('/_location_interest$/', $field) && trim((string)$value) !== '' && !$showNameProvided) {
                    $update_data['show_name'] = sanitize($value);
                }
            }

            $existingLeadColumns = array_keys($existingLead);
            $extra_data = $existingExtra;
            $standardMappedFields = array_merge($generic_fields, ['interested_in', 'show_name', 'first_name', 'last_name', 'company_name', 'designation', 'mobile', 'personal_linkedin', 'company_linkedin']);

            foreach ($_POST as $field => $value) {
                if ($field === 'action' || $field === 'register' || $field === 'show_location') {
                    continue;
                }

                if (in_array($field, $standardMappedFields, true)) {
                    continue;
                }

                if (in_array($field, $existingLeadColumns, true)) {
                    if (is_array($value)) {
                        $clean_values = array_filter(array_map('sanitize', $value), function ($item) {
                            return trim((string)$item) !== '';
                        });
                        $update_data[$field] = implode(', ', $clean_values);
                    } else {
                        $update_data[$field] = sanitize($value);
                    }
                    continue;
                }

                $extra_data[$field] = sanitizeInput($value);
            }

            if ($extra_data !== $existingExtra) {
                $update_data['every_catch_crm'] = json_encode($extra_data, JSON_UNESCAPED_UNICODE);
            }

            if (empty($update_data)) {
                echo json_encode(['status' => 'success', 'message' => 'No profile updates were submitted']);
                exit;
            }

            $result = $db->updateLeadByEmail($email, $update_data);
            if ($result !== false) {
                echo json_encode(['status' => 'success', 'message' => 'Profile updated successfully']);
            } else {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => 'Failed to update profile']);
            }
            exit;

        case 'generate_badge':
            generateBadgeWithRole($email);
            exit;

        default:
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Unknown action']);
            exit;
    }
}

// ==================== HANDLE PROFILE PICTURE UPLOAD ====================
function handleProfilePictureUpload($email) {
    global $db;
    $upload_dir = $_SERVER['DOCUMENT_ROOT'] . '/uploads/';
    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }
    
    $file = $_FILES['profile_pic'];
    $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $max_size = 5 * 1024 * 1024;
    
    if (!in_array($file['type'], $allowed_types)) {
        $_SESSION['upload_error'] = 'Invalid file type. Please upload an image (JPG, PNG, GIF, WebP).';
        return;
    }
    if ($file['size'] > $max_size) {
        $_SESSION['upload_error'] = 'File too large. Maximum size is 5MB.';
        return;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $_SESSION['upload_error'] = 'Upload error: ' . $file['error'];
        return;
    }
    
    $safe_email = preg_replace('/[^a-zA-Z0-9]/', '_', $email);
    $filename = 'profile_' . $safe_email . '_' . time() . '.' . pathinfo($file['name'], PATHINFO_EXTENSION);
    $filepath = $upload_dir . $filename;
    
    if (move_uploaded_file($file['tmp_name'], $filepath)) {
        $relative_path = '/uploads/' . $filename;
        $customer = $db->getLeadByEmail($email);
        $updateFields = [];
        if (is_array($customer) && array_key_exists('profile_pic_url', $customer)) {
            $updateFields['profile_pic_url'] = $relative_path;
        }
        if (is_array($customer) && array_key_exists('profile_pic', $customer)) {
            $updateFields['profile_pic'] = $relative_path;
        }
        if (count($updateFields) > 0) {
            $db->updateLeadByEmail($email, $updateFields);
        }
        $_SESSION['upload_success'] = 'Profile picture uploaded successfully!';
    } else {
        $_SESSION['upload_error'] = 'Failed to upload file.';
    }
    
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ==================== GENERATE BADGE WITH ROLE ====================
function generateBadgeWithRole($email) {
    global $db;
    $customer = $db->getLeadByEmail($email);
    
    if (!$customer || !$customer['profile_pic_url']) {
        header('Content-Type: application/json');
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'No profile picture found']);
        exit;
    }
    
    $pic_path = $_SERVER['DOCUMENT_ROOT'] . $customer['profile_pic_url'];
    if (!file_exists($pic_path)) {
        header('Content-Type: application/json');
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Profile picture not found']);
        exit;
    }
    
    $role = htmlspecialchars($customer['interested_in'] ?? 'Attendee');
    $image_info = getimagesize($pic_path);
    $mime_type = $image_info['mime'] ?? 'image/jpeg';
    
    if ($mime_type === 'image/png') {
        $image = imagecreatefrompng($pic_path);
    } elseif ($mime_type === 'image/gif') {
        $image = imagecreatefromgif($pic_path);
    } elseif ($mime_type === 'image/webp') {
        $image = imagecreatefromwebp($pic_path);
    } else {
        $image = imagecreatefromjpeg($pic_path);
    }
    
    if (!$image) {
        header('Content-Type: application/json');
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to process image']);
        exit;
    }
    
    $width = imagesx($image);
    $height = imagesy($image);
    $overlay_height = 100;
    $overlay_color = imagecolorallocatealpha($image, 0, 0, 0, 50);
    imagefilledrectangle($image, 0, $height - $overlay_height, $width, $height, $overlay_color);
    
    $font_size = 4;
    $text_color = imagecolorallocate($image, 255, 255, 255);
    $text_width = strlen($role) * imagefontwidth($font_size);
    $text_x = ($width - $text_width) / 2;
    $text_y = $height - 50;
    
    imagestring($image, $font_size, $text_x, $text_y, $role, $text_color);
    
    header('Content-Type: image/jpeg');
    header('Content-Disposition: attachment; filename="badge_' . preg_replace('/[^a-zA-Z0-9]/', '_', $email) . '.jpg"');
    imagejpeg($image, null, 95);
    imagedestroy($image);
    exit;
}

// ==================== DETERMINE BILLING TIER ====================
function getBillingTier($customer_data, $location_packages) {
    $role = $customer_data['interested_in'] ?? '';
    $sumup_link = $customer_data['sumup_custom_link'] ?? null;
    $location = $customer_data['show_name'] ?? '';
    
    if (!empty($sumup_link)) {
        return [
            'tier' => 'custom_discount',
            'role' => 'Custom Discount',
            'url' => $sumup_link,
            'description' => 'A custom discount has been authorized for your account'
        ];
    }
    
    if ($role === 'Keynote Panelist') {
        return [
            'tier' => 'vip_delegate',
            'role' => 'Keynote Panelist',
            'url' => 'https://b2bgrowthexpo.com/vip-delegate-ticket/',
            'description' => 'Your complementary Keynote Panelist opportunity requires an active VIP Delegate Ticket'
        ];
    }
    
    if (in_array($role, ['Keynote Speaker', 'Workshop Speaker', 'Seminar Speaker'])) {
        return [
            'tier' => 'speaker',
            'role' => $role,
            'url' => 'https://b2bgrowthexpo.com/speaker-packages/',
            'description' => 'Speaking Package Details'
        ];
    }
    
    if ($role === 'Exhibitor' && isset($location_packages[$location])) {
        return [
            'tier' => 'exhibitor',
            'role' => 'Exhibitor',
            'url' => $location_packages[$location],
            'description' => ucfirst($location) . ' Stand Packages'
        ];
    }
    
    return [
        'tier' => 'standard',
        'role' => 'Attendee',
        'url' => 'https://b2bgrowthexpo.com/event-tickets/',
        'description' => 'Standard Event Access'
    ];
}

$billing_info = getBillingTier($customer_data, $location_packages);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - B2B Growth Expo</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            color: #333;
        }

        .navbar {
            background: rgba(0, 0, 0, 0.95);
            color: white;
            padding: 15px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.2);
        }

        .navbar .navbar-brand {
            display: flex;
            align-items: center;
            gap: 14px;
            color: white;
            text-decoration: none;
        }

        .navbar .navbar-brand img {
            height: 42px;
            width: auto;
            display: block;
            border-radius: 6px;
        }

        .navbar .navbar-brand span {
            font-size: 22px;
            font-weight: 700;
            color: white;
        }

        .navbar .nav-links {
            display: flex;
            gap: 20px;
            align-items: center;
        }

        .navbar a {
            color: white;
            text-decoration: none;
            font-size: 13px;
            transition: color 0.3s ease;
        }

        .navbar a:hover {
            color: #667eea;
        }

        .navbar .logout-btn {
            background: #667eea;
            padding: 8px 16px;
            border-radius: 4px;
            border: none;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.3s ease;
        }

        .navbar .logout-btn:hover {
            background: #764ba2;
        }

        .container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 40px 20px;
        }

        .header {
            background: white;
            padding: 30px;
            border-radius: 8px;
            margin-bottom: 30px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }

        .header h2 {
            font-size: 28px;
            margin-bottom: 10px;
            color: #333;
        }

        .header p {
            color: #666;
            font-size: 14px;
        }

        .main-layout {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 30px;
        }

        .profile-section {
            background: white;
            border-radius: 8px;
            padding: 30px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }

        .profile-section h3 {
            font-size: 18px;
            margin-bottom: 20px;
            color: #333;
            padding-bottom: 10px;
            border-bottom: 2px solid #667eea;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 8px;
            color: #333;
            font-size: 13px;
        }

        .form-group input,
        .form-group textarea,
        .form-group select,
        .multi-select-input {
            width: 100%;
            padding: 12px;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-size: 13px;
            font-family: inherit;
            transition: all 0.3s ease;
        }

        .form-group textarea {
            min-height: 140px;
            resize: vertical;
            overflow: auto;
        }

        .auto-expand {
            min-height: 140px;
        }

        .form-group input:focus,
        .form-group textarea:focus,
        .form-group select:focus,
        .multi-select-input:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }

        /* Multi-select custom dropdown styling */
        .multi-select {
            position: relative;
        }

        .multi-select-input {
            display: flex;
            align-items: center;
            justify-content: space-between;
            min-height: 44px;
            gap: 8px;
            cursor: pointer;
            background: #fff;
        }

        .multi-select-input .placeholder {
            color: #888;
        }

        .multi-select-dropdown {
            position: absolute;
            left: 0;
            right: 0;
            background: #fff;
            border: 1px solid #ddd;
            box-shadow: 0 6px 18px rgba(0,0,0,0.08);
            border-radius: 4px;
            z-index: 30;
            max-height: 220px;
            overflow: auto;
            padding: 8px;
            margin-top: 6px;
        }

        .ms-option {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 8px 10px;
            border-radius: 4px;
            cursor: pointer;
        }

        .ms-option-label {
            display: flex;
            align-items: center;
            gap: 10px;
            flex: 1;
            cursor: pointer;
            user-select: none;
        }

        .ms-option:hover {
            background: #f3f4f6;
        }

        .interest-sections {
            margin-top: 20px;
            padding: 18px;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            background: #f8fafc;
        }

        .interest-section {
            margin-bottom: 24px;
        }

        .interest-section:last-child {
            margin-bottom: 0;
        }

        .section-heading {
            font-size: 16px;
            margin-bottom: 16px;
            color: #1f2937;
        }

        .radio-group,
        .checkbox-group {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
        }

        .radio-group label,
        .checkbox-group label {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            font-size: 13px;
            color: #334155;
        }

        .country-phone-row .country-phone {
            display: flex;
            gap: 10px;
        }

        .country-code-select {
            min-width: 110px;
            padding: 12px;
            border: 1px solid #ddd;
            border-radius: 4px;
            background: #fff;
            font-family: inherit;
            font-size: 13px;
        }

        .interest-sections textarea,
        .interest-sections input,
        .interest-sections select {
            width: 100%;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
        }

        .btn-primary {
            background: #667eea;
            color: white;
            padding: 12px 24px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-weight: 600;
            font-size: 13px;
            transition: all 0.3s ease;
            width: 100%;
        }

        .btn-primary:hover {
            background: #764ba2;
            transform: translateY(-1px);
        }

        .btn-primary.loading {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .billing-section,
        .badge-section {
            background: white;
            border-radius: 8px;
            padding: 30px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }

        .billing-section {
            margin-bottom: 30px;
        }

        .billing-section h3,
        .badge-section h3 {
            font-size: 18px;
            margin-bottom: 20px;
            color: #333;
            padding-bottom: 10px;
            border-bottom: 2px solid #667eea;
        }

        .billing-card {
            border: 2px solid #e5e7eb;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 20px;
            transition: all 0.3s ease;
        }

        .billing-card.custom-discount {
            background: linear-gradient(135deg, #fef08a 0%, #fcd34d 100%);
            border-color: #fbbf24;
        }

        .billing-card.vip-delegate {
            background: linear-gradient(135deg, #dbeafe 0%, #bfdbfe 100%);
            border-color: #3b82f6;
        }

        .billing-card.speaker {
            background: linear-gradient(135deg, #d1fae5 0%, #a7f3d0 100%);
            border-color: #10b981;
        }

        .billing-card.exhibitor {
            background: linear-gradient(135deg, #e9d5ff 0%, #d8b4fe 100%);
            border-color: #a855f7;
        }

        .billing-card h4 {
            font-size: 16px;
            margin-bottom: 10px;
            color: #1f2937;
        }

        .billing-card p,
        .billing-card-description,
        .billing-note {
            font-size: 13px;
            color: #4b5563;
            margin-bottom: 15px;
            line-height: 1.6;
        }

        .billing-sumup-link,
        .billing-sumup-placeholder {
            font-size: 13px;
            margin-top: 10px;
            padding: 12px;
            border-radius: 8px;
            background: #f8fafc;
            border: 1px solid #e5e7eb;
            color: #1f2937;
        }

        .billing-sumup-link a {
            color: #2563eb;
            text-decoration: none;
            font-weight: 600;
        }

        .billing-sumup-link a:hover {
            text-decoration: underline;
        }

        .billing-card-badge {
            display: inline-block;
            background: rgba(0, 0, 0, 0.1);
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 15px;
            color: #1f2937;
        }

        .billing-select {
            width: 100%;
            padding: 12px;
            border-radius: 6px;
            border: 1px solid #d1d5db;
            background: #fff;
            font-family: inherit;
            font-size: 14px;
            margin-top: 8px;
        }

        .billing-submenu {
            margin-top: 18px;
            padding: 15px;
            border-radius: 8px;
            background: #f8fafc;
            border: 1px solid #e5e7eb;
        }

        .billing-status-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 16px;
            margin-bottom: 16px;
            background: #eef2ff;
            border-radius: 8px;
            border: 1px solid #c7d2fe;
            color: #1e3a8a;
            font-weight: 700;
        }

        .lightbox-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.75);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            padding: 20px;
        }

        .lightbox-content {
            width: min(1200px, 100%);
            height: min(90vh, 850px);
            background: #fff;
            border-radius: 14px;
            overflow: hidden;
            position: relative;
            box-shadow: 0 20px 60px rgba(15, 23, 42, 0.35);
        }

        .lightbox-close {
            position: absolute;
            top: 14px;
            right: 14px;
            width: 36px;
            height: 36px;
            border: none;
            border-radius: 50%;
            background: rgba(15, 23, 42, 0.85);
            color: white;
            font-size: 20px;
            cursor: pointer;
            z-index: 2;
        }

        .lightbox-content iframe {
            width: 100%;
            height: 100%;
            border: 0;
        }

        .btn-checkout {
            background: #667eea;
            color: white;
            padding: 12px 24px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-weight: 600;
            font-size: 13px;
            text-decoration: none;
            display: inline-block;
            transition: all 0.3s ease;
            width: 100%;
            text-align: center;
        }

        .btn-checkout:hover {
            background: #764ba2;
            transform: translateY(-1px);
        }

        .badge-upload-area {
            border: 2px dashed #ddd;
            border-radius: 8px;
            padding: 20px;
            text-align: center;
            margin-bottom: 20px;
            cursor: pointer;
            transition: all 0.3s ease;
            background: #f9fafb;
        }

        .badge-upload-area:hover {
            border-color: #667eea;
            background: #f3f4f6;
        }

        .badge-upload-area.dragover {
            border-color: #667eea;
            background: #eef2ff;
        }

        .badge-upload-area input[type="file"] {
            display: none;
        }

        .badge-upload-icon {
            font-size: 32px;
            margin-bottom: 10px;
        }

        .badge-upload-text {
            font-size: 13px;
            color: #666;
        }

        .badge-preview {
            margin-bottom: 20px;
            text-align: center;
        }

        .badge-preview img {
            max-width: 100%;
            max-height: 300px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }

        .badge-actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }

        .alert {
            padding: 15px;
            border-radius: 4px;
            margin-bottom: 20px;
            font-size: 13px;
        }

        .alert.success {
            background: #d1fae5;
            color: #065f46;
            border-left: 4px solid #10b981;
        }

        .alert.error {
            background: #fee2e2;
            color: #7f1d1d;
            border-left: 4px solid #ef4444;
        }

        @media (max-width: 1024px) {
            .main-layout {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 640px) {
            .navbar {
                flex-direction: column;
                gap: 15px;
            }

            .navbar .nav-links {
                width: 100%;
                justify-content: space-between;
                flex-wrap: wrap;
            }

            .form-row {
                grid-template-columns: 1fr;
            }

            .badge-actions {
                grid-template-columns: 1fr;
            }
        }

        body.read-only-view a,
        body.read-only-view button,
        body.read-only-view input,
        body.read-only-view select,
        body.read-only-view textarea,
        body.read-only-view label,
        body.read-only-view .navbar-brand,
        body.read-only-view .badge-upload-area,
        body.read-only-view .multi-select,
        body.read-only-view .billing-sumup-link a,
        body.read-only-view .badge-actions button {
            pointer-events: none !important;
            cursor: default !important;
        }

        body.read-only-view a {
            text-decoration: none !important;
            color: inherit !important;
        }

        body.read-only-view input,
        body.read-only-view select,
        body.read-only-view textarea,
        body.read-only-view button {
            background-color: #f3f4f6 !important;
            color: #4b5563 !important;
        }

        body.read-only-view .billing-sumup-link a {
            opacity: 0.65;
        }

        body.read-only-view .navbar,
        body.read-only-view .header,
        body.read-only-view .profile-section {
            user-select: text;
        }
    </style>
</head>
<body class="<?php echo $is_read_only_view ? 'read-only-view' : ''; ?>">
    <div class="navbar">
        <a href="https://b2bgrowthexpo.com" target="_blank" rel="noopener noreferrer" class="navbar-brand">
            <img src="Images/B2B.png" alt="B2B Growth Expo Logo">
            <span>B2B Growth Expo</span>
        </a>
        <div class="nav-links">
            <a href="index.php">Home</a>
            <a href="mailto:support@b2bgrowthhub.com" class="support-link">Support</a>
            <button class="logout-btn" onclick="logout()">➜] Logout</button>
        </div>
    </div>

    <div class="container">
        <div class="header">
            <h2>Welcome, <?php echo htmlspecialchars($first_name . ' ' . $last_name); ?>!<?php echo $is_read_only_view ? ' (Staff read-only view)' : ''; ?></h2>
            <p><?php echo $is_read_only_view ? 'Viewing the completed registration in read-only mode. Staff cannot modify this customer profile.' : 'Manage your profile, access event packages, and generate your attendee badge below'; ?></p>
        </div>

        <div class="main-layout">
            <!-- LEFT COLUMN: PROFILE EDITING -->
            <div>
                <div class="profile-section">
                    <h3>💻 Interested In</h3>

                    <?php if (isset($_SESSION['upload_success'])): ?>
                        <div class="alert success">
                            <?php echo $_SESSION['upload_success']; unset($_SESSION['upload_success']); ?>
                        </div>
                    <?php endif; ?>

                    <?php if (isset($_SESSION['upload_error'])): ?>
                        <div class="alert error">
                            <?php echo $_SESSION['upload_error']; unset($_SESSION['upload_error']); ?>
                        </div>
                    <?php endif; ?>

                    <form id="profileForm">
                        <div class="form-group">
                            <label>Select one or more fields</label>
                            <?php
                                $interests = [
                                    'Exhibitor' => 'https://b2bgrowthexpo.com/birmingham-exhibitor-onboarding/',
                                    'Keynote Speaker' => 'https://b2bgrowthexpo.com/speakers-registration/',
                                    'Seminar Speaker' => 'https://b2bgrowthexpo.com/speakers-registration/',
                                    'Workshop Speaker' => 'https://b2bgrowthexpo.com/speakers-registration/',
                                    'Keynote Panelist' => 'https://b2bgrowthexpo.com/speakers-registration/',
                                    'Pitch Investor' => 'https://b2bgrowthexpo.com/pinnacle-pitch-fest-bootcamp-beyond/',
                                    'Partner' => 'https://b2bgrowthexpo.com/partners/',
                                    'Member' => 'https://b2bgrowthexpo.com/membership/',
                                    'Sponsor' => 'https://b2bgrowthexpo.com/sponsors/'
                                ];
                                $interested_selected = array_filter(array_map('trim', explode(',', strtolower($interested_in_raw))));
                            ?>
                            <div class="multi-select" id="interestedSelect" data-selected='<?php echo json_encode($interested_selected); ?>'>
                                <div class="multi-select-input" id="interestedInput" tabindex="0">
                                    <span class="placeholder">Select one or more interests...</span>
                                </div>

                                <div class="multi-select-dropdown" id="interestedDropdown" style="display:none;">
                                    <?php foreach ($interests as $interest => $formUrl): ?>
                                        <?php $isSelected = in_array(strtolower($interest), $interested_selected, true); ?>
                                        <div class="ms-option" data-value="<?php echo htmlspecialchars($interest); ?>" data-form-url="<?php echo htmlspecialchars($formUrl); ?>">
                                            <label class="ms-option-label">
                                                <input type="checkbox" value="<?php echo htmlspecialchars($interest); ?>" <?php echo $isSelected ? 'checked' : ''; ?>>
                                                <?php echo htmlspecialchars($interest); ?>
                                            </label>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <input type="hidden" name="interested_in" id="interested_in_input" value="<?php echo htmlspecialchars($interested_in); ?>">
                                <input type="hidden" name="show_name" id="show_name_input" value="<?php echo htmlspecialchars($customer_data['show_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                            <div id="interestSections" class="interest-sections">
                                <div class="interest-section" data-interest="Exhibitor" style="display:none;">
                                    <h4 class="section-heading">Exhibitor Registration</h4>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Full Name*</label>
                                            <input type="text" name="exhibitor_full_name" value="<?php echo leadValue('exhibitor_full_name'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Company Name*</label>
                                            <input type="text" name="exhibitor_company_name" value="<?php echo leadValue('exhibitor_company_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Email*</label>
                                            <input type="email" name="exhibitor_email" value="<?php echo leadValue('exhibitor_email'); ?>">
                                        </div>
                                        <div class="form-group country-phone-row">
                                            <label>Phone Number*</label>
                                            <div class="country-phone">
                                                <select name="exhibitor_phone_cc" class="country-code-select">
                                                    <option value="+44" <?php echo leadSelected('exhibitor_phone_cc', '+44'); ?>>+44</option>
                                                    <option value="+1" <?php echo leadSelected('exhibitor_phone_cc', '+1'); ?>>+1</option>
                                                    <option value="+91" <?php echo leadSelected('exhibitor_phone_cc', '+91'); ?>>+91</option>
                                                    <option value="+971" <?php echo leadSelected('exhibitor_phone_cc', '+971'); ?>>+971</option>
                                                    <option value="+61" <?php echo leadSelected('exhibitor_phone_cc', '+61'); ?>>+61</option>
                                                </select>
                                                <input type="tel" name="exhibitor_phone" placeholder="Phone number" value="<?php echo leadValue('exhibitor_phone'); ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Website*</label>
                                            <input type="url" name="exhibitor_website" value="<?php echo leadValue('exhibitor_website'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Select location of Interest*</label>
                                            <select name="exhibitor_location_interest">
                                                <option value="Basingstoke" <?php echo leadSelected('exhibitor_location_interest', 'Basingstoke'); ?>>Basingstoke</option>
                                                <option value="Birmingham" <?php echo leadSelected('exhibitor_location_interest', 'Birmingham'); ?>>Birmingham</option>
                                                <option value="Bournemouth" <?php echo leadSelected('exhibitor_location_interest', 'Bournemouth'); ?>>Bournemouth</option>
                                                <option value="Cardiff" <?php echo leadSelected('exhibitor_location_interest', 'Cardiff'); ?>>Cardiff</option>
                                                <option value="Dubai" <?php echo leadSelected('exhibitor_location_interest', 'Dubai'); ?>>Dubai</option>
                                                <option value="Edinburgh" <?php echo leadSelected('exhibitor_location_interest', 'Edinburgh'); ?>>Edinburgh</option>
                                                <option value="London" <?php echo leadSelected('exhibitor_location_interest', 'London'); ?>>London</option>
                                                <option value="Manchester" <?php echo leadSelected('exhibitor_location_interest', 'Manchester'); ?>>Manchester</option>
                                                <option value="Milton Keynes" <?php echo leadSelected('exhibitor_location_interest', 'Milton Keynes'); ?>>Milton Keynes</option>
                                                <option value="Mumbai" <?php echo leadSelected('exhibitor_location_interest', 'Mumbai'); ?>>Mumbai</option>
                                                <option value="Portsmouth" <?php echo leadSelected('exhibitor_location_interest', 'Portsmouth'); ?>>Portsmouth</option>
                                                <option value="Southampton" <?php echo leadSelected('exhibitor_location_interest', 'Southampton'); ?>>Southampton</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>About Company*</label>
                                        <textarea name="exhibitor_about_company" class="auto-expand" placeholder="Tell us about your company"><?php echo leadValue('exhibitor_about_company'); ?></textarea>
                                    </div>
                                </div>

                                <div class="interest-section" data-interest="Keynote Speaker" style="display:none;">
                                    <h4 class="section-heading">Speaker Registration</h4>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>First Name*</label>
                                            <input type="text" name="speaker_first_name" value="<?php echo leadValue('speaker_first_name'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Last Name*</label>
                                            <input type="text" name="speaker_last_name" value="<?php echo leadValue('speaker_last_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Email*</label>
                                            <input type="email" name="speaker_email" value="<?php echo leadValue('speaker_email'); ?>">
                                        </div>
                                        <div class="form-group country-phone-row">
                                            <label>Mobile number*</label>
                                            <div class="country-phone">
                                                <select name="speaker_phone_cc" class="country-code-select">
                                                    <option value="+44" <?php echo leadSelected('speaker_phone_cc', '+44'); ?>>+44</option>
                                                    <option value="+1" <?php echo leadSelected('speaker_phone_cc', '+1'); ?>>+1</option>
                                                    <option value="+91" <?php echo leadSelected('speaker_phone_cc', '+91'); ?>>+91</option>
                                                    <option value="+971" <?php echo leadSelected('speaker_phone_cc', '+971'); ?>>+971</option>
                                                    <option value="+61" <?php echo leadSelected('speaker_phone_cc', '+61'); ?>>+61</option>
                                                </select>
                                                <input type="tel" name="speaker_phone" placeholder="Mobile number" value="<?php echo leadValue('speaker_phone'); ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>LinkedIn Profile Link*</label>
                                            <input type="url" name="speaker_linkedin" value="<?php echo leadValue('speaker_linkedin'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Business Name*</label>
                                            <input type="text" name="speaker_business_name" value="<?php echo leadValue('speaker_business_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Your Corporate Title*</label>
                                            <input type="text" name="speaker_corporate_title" value="<?php echo leadValue('speaker_corporate_title'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Business LinkedIn Page or Website*</label>
                                            <input type="url" name="speaker_business_page" value="<?php echo leadValue('speaker_business_page'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Select Location of Interest*</label>
                                            <select name="speaker_location_interest">
                                                <option value="Basingstoke" <?php echo leadSelected('speaker_location_interest', 'Basingstoke'); ?>>Basingstoke</option>
                                                <option value="Birmingham" <?php echo leadSelected('speaker_location_interest', 'Birmingham'); ?>>Birmingham</option>
                                                <option value="Bournemouth" <?php echo leadSelected('speaker_location_interest', 'Bournemouth'); ?>>Bournemouth</option>
                                                <option value="Cardiff" <?php echo leadSelected('speaker_location_interest', 'Cardiff'); ?>>Cardiff</option>
                                                <option value="Dubai" <?php echo leadSelected('speaker_location_interest', 'Dubai'); ?>>Dubai</option>
                                                <option value="Edinburgh" <?php echo leadSelected('speaker_location_interest', 'Edinburgh'); ?>>Edinburgh</option>
                                                <option value="London" <?php echo leadSelected('speaker_location_interest', 'London'); ?>>London</option>
                                                <option value="Manchester" <?php echo leadSelected('speaker_location_interest', 'Manchester'); ?>>Manchester</option>
                                                <option value="Milton Keynes" <?php echo leadSelected('speaker_location_interest', 'Milton Keynes'); ?>>Milton Keynes</option>
                                                <option value="Mumbai" <?php echo leadSelected('speaker_location_interest', 'Mumbai'); ?>>Mumbai</option>
                                                <option value="Portsmouth" <?php echo leadSelected('speaker_location_interest', 'Portsmouth'); ?>>Portsmouth</option>
                                                <option value="Southampton" <?php echo leadSelected('speaker_location_interest', 'Southampton'); ?>>Southampton</option>
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label>Year of Experience as Public Speaker*</label>
                                            <input type="text" name="speaker_experience" placeholder="e.g. 5 years" value="<?php echo leadValue('speaker_experience'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Experience Range*</label>
                                        <div class="radio-group">
                                            <label><input type="radio" name="speaker_experience_range" value="1-3" <?php echo leadRadioChecked('speaker_experience_range', '1-3'); ?>>1-3</label>
                                            <label><input type="radio" name="speaker_experience_range" value="3-5" <?php echo leadRadioChecked('speaker_experience_range', '3-5'); ?>>3-5</label>
                                            <label><input type="radio" name="speaker_experience_range" value="5-10" <?php echo leadRadioChecked('speaker_experience_range', '5-10'); ?>>5-10</label>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Mention Title of Your Talk*</label>
                                        <input type="text" name="speaker_talk_title" value="<?php echo leadValue('speaker_talk_title'); ?>">
                                    </div>
                                    <div class="form-group">
                                        <label>Describe your talk session*</label>
                                        <textarea name="speaker_talk_description"><?php echo leadValue('speaker_talk_description'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Describe your business profile*</label>
                                        <textarea name="speaker_business_profile"><?php echo leadValue('speaker_business_profile'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Speaker Bio*</label>
                                        <textarea name="speaker_bio"><?php echo leadValue('speaker_bio'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Take Away or Key Learning for Audience from Session*</label>
                                        <textarea name="speaker_takeaway"><?php echo leadValue('speaker_takeaway'); ?></textarea>
                                    </div>
                                </div>
                                <div class="interest-section" data-interest="Seminar Speaker" style="display:none;">
                                    <h4 class="section-heading">Speaker Registration</h4>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>First Name*</label>
                                            <input type="text" name="seminar_speaker_first_name" value="<?php echo leadValue('seminar_speaker_first_name'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Last Name*</label>
                                            <input type="text" name="seminar_speaker_last_name" value="<?php echo leadValue('seminar_speaker_last_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Email*</label>
                                            <input type="email" name="seminar_speaker_email" value="<?php echo leadValue('seminar_speaker_email'); ?>">
                                        </div>
                                        <div class="form-group country-phone-row">
                                            <label>Mobile number*</label>
                                            <div class="country-phone">
                                                <select name="seminar_speaker_phone_cc" class="country-code-select">
                                                    <option value="+44" <?php echo leadSelected('seminar_speaker_phone_cc', '+44'); ?>>+44</option>
                                                    <option value="+1" <?php echo leadSelected('seminar_speaker_phone_cc', '+1'); ?>>+1</option>
                                                    <option value="+91" <?php echo leadSelected('seminar_speaker_phone_cc', '+91'); ?>>+91</option>
                                                    <option value="+971" <?php echo leadSelected('seminar_speaker_phone_cc', '+971'); ?>>+971</option>
                                                    <option value="+61" <?php echo leadSelected('seminar_speaker_phone_cc', '+61'); ?>>+61</option>
                                                </select>
                                                <input type="tel" name="seminar_speaker_phone" placeholder="Mobile number" value="<?php echo leadValue('seminar_speaker_phone'); ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>LinkedIn Profile Link*</label>
                                            <input type="url" name="seminar_speaker_linkedin" value="<?php echo leadValue('seminar_speaker_linkedin'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Business Name*</label>
                                            <input type="text" name="seminar_speaker_business_name" value="<?php echo leadValue('seminar_speaker_business_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Your Corporate Title*</label>
                                            <input type="text" name="seminar_speaker_corporate_title" value="<?php echo leadValue('seminar_speaker_corporate_title'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Business LinkedIn Page or Website*</label>
                                            <input type="url" name="seminar_speaker_business_page" value="<?php echo leadValue('seminar_speaker_business_page'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Select Location of Interest*</label>
                                            <select name="seminar_speaker_location_interest">
                                                <option value="Basingstoke" <?php echo leadSelected('seminar_speaker_location_interest', 'Basingstoke'); ?>>Basingstoke</option>
                                                <option value="Birmingham" <?php echo leadSelected('seminar_speaker_location_interest', 'Birmingham'); ?>>Birmingham</option>
                                                <option value="Bournemouth" <?php echo leadSelected('seminar_speaker_location_interest', 'Bournemouth'); ?>>Bournemouth</option>
                                                <option value="Cardiff" <?php echo leadSelected('seminar_speaker_location_interest', 'Cardiff'); ?>>Cardiff</option>
                                                <option value="Dubai" <?php echo leadSelected('seminar_speaker_location_interest', 'Dubai'); ?>>Dubai</option>
                                                <option value="Edinburgh" <?php echo leadSelected('seminar_speaker_location_interest', 'Edinburgh'); ?>>Edinburgh</option>
                                                <option value="London" <?php echo leadSelected('seminar_speaker_location_interest', 'London'); ?>>London</option>
                                                <option value="Manchester" <?php echo leadSelected('seminar_speaker_location_interest', 'Manchester'); ?>>Manchester</option>
                                                <option value="Milton Keynes" <?php echo leadSelected('seminar_speaker_location_interest', 'Milton Keynes'); ?>>Milton Keynes</option>
                                                <option value="Mumbai" <?php echo leadSelected('seminar_speaker_location_interest', 'Mumbai'); ?>>Mumbai</option>
                                                <option value="Portsmouth" <?php echo leadSelected('seminar_speaker_location_interest', 'Portsmouth'); ?>>Portsmouth</option>
                                                <option value="Southampton" <?php echo leadSelected('seminar_speaker_location_interest', 'Southampton'); ?>>Southampton</option>
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label>Year of Experience as Public Speaker*</label>
                                            <input type="text" name="seminar_speaker_experience" placeholder="e.g. 5 years" value="<?php echo leadValue('seminar_speaker_experience'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Experience Range*</label>
                                        <div class="radio-group">
                                            <label><input type="radio" name="seminar_speaker_experience_range" value="1-3" <?php echo leadRadioChecked('seminar_speaker_experience_range', '1-3'); ?>>1-3</label>
                                            <label><input type="radio" name="seminar_speaker_experience_range" value="3-5" <?php echo leadRadioChecked('seminar_speaker_experience_range', '3-5'); ?>>3-5</label>
                                            <label><input type="radio" name="seminar_speaker_experience_range" value="5-10" <?php echo leadRadioChecked('seminar_speaker_experience_range', '5-10'); ?>>5-10</label>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Mention Title of Your Talk*</label>
                                        <input type="text" name="seminar_speaker_talk_title" value="<?php echo leadValue('seminar_speaker_talk_title'); ?>">
                                    </div>
                                    <div class="form-group">
                                        <label>Describe your talk session*</label>
                                        <textarea name="seminar_speaker_talk_description"><?php echo leadValue('seminar_speaker_talk_description'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Describe your business profile*</label>
                                        <textarea name="seminar_speaker_business_profile"><?php echo leadValue('seminar_speaker_business_profile'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Speaker Bio*</label>
                                        <textarea name="seminar_speaker_bio"><?php echo leadValue('seminar_speaker_bio'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Take Away or Key Learning for Audience from Session*</label>
                                        <textarea name="seminar_speaker_takeaway"><?php echo leadValue('seminar_speaker_takeaway'); ?></textarea>
                                    </div>
                                </div>
                                <div class="interest-section" data-interest="Workshop Speaker" style="display:none;">
                                    <h4 class="section-heading">Speaker Registration</h4>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>First Name*</label>
                                            <input type="text" name="workshop_speaker_first_name" value="<?php echo leadValue('workshop_speaker_first_name'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Last Name*</label>
                                            <input type="text" name="workshop_speaker_last_name" value="<?php echo leadValue('workshop_speaker_last_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Email*</label>
                                            <input type="email" name="workshop_speaker_email" value="<?php echo leadValue('workshop_speaker_email'); ?>">
                                        </div>
                                        <div class="form-group country-phone-row">
                                            <label>Mobile number*</label>
                                            <div class="country-phone">
                                                <select name="workshop_speaker_phone_cc" class="country-code-select">
                                                    <option value="+44" <?php echo leadSelected('workshop_speaker_phone_cc', '+44'); ?>>+44</option>
                                                    <option value="+1" <?php echo leadSelected('workshop_speaker_phone_cc', '+1'); ?>>+1</option>
                                                    <option value="+91" <?php echo leadSelected('workshop_speaker_phone_cc', '+91'); ?>>+91</option>
                                                    <option value="+971" <?php echo leadSelected('workshop_speaker_phone_cc', '+971'); ?>>+971</option>
                                                    <option value="+61" <?php echo leadSelected('workshop_speaker_phone_cc', '+61'); ?>>+61</option>
                                                </select>
                                                <input type="tel" name="workshop_speaker_phone" placeholder="Mobile number" value="<?php echo leadValue('workshop_speaker_phone'); ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>LinkedIn Profile Link*</label>
                                            <input type="url" name="workshop_speaker_linkedin" value="<?php echo leadValue('workshop_speaker_linkedin'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Business Name*</label>
                                            <input type="text" name="workshop_speaker_business_name" value="<?php echo leadValue('workshop_speaker_business_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Your Corporate Title*</label>
                                            <input type="text" name="workshop_speaker_corporate_title" value="<?php echo leadValue('workshop_speaker_corporate_title'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Business LinkedIn Page or Website*</label>
                                            <input type="url" name="workshop_speaker_business_page" value="<?php echo leadValue('workshop_speaker_business_page'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Select Location of Interest*</label>
                                            <select name="workshop_speaker_location_interest">
                                                <option value="Basingstoke" <?php echo leadSelected('workshop_speaker_location_interest', 'Basingstoke'); ?>>Basingstoke</option>
                                                <option value="Birmingham" <?php echo leadSelected('workshop_speaker_location_interest', 'Birmingham'); ?>>Birmingham</option>
                                                <option value="Bournemouth" <?php echo leadSelected('workshop_speaker_location_interest', 'Bournemouth'); ?>>Bournemouth</option>
                                                <option value="Cardiff" <?php echo leadSelected('workshop_speaker_location_interest', 'Cardiff'); ?>>Cardiff</option>
                                                <option value="Dubai" <?php echo leadSelected('workshop_speaker_location_interest', 'Dubai'); ?>>Dubai</option>
                                                <option value="Edinburgh" <?php echo leadSelected('workshop_speaker_location_interest', 'Edinburgh'); ?>>Edinburgh</option>
                                                <option value="London" <?php echo leadSelected('workshop_speaker_location_interest', 'London'); ?>>London</option>
                                                <option value="Manchester" <?php echo leadSelected('workshop_speaker_location_interest', 'Manchester'); ?>>Manchester</option>
                                                <option value="Milton Keynes" <?php echo leadSelected('workshop_speaker_location_interest', 'Milton Keynes'); ?>>Milton Keynes</option>
                                                <option value="Mumbai" <?php echo leadSelected('workshop_speaker_location_interest', 'Mumbai'); ?>>Mumbai</option>
                                                <option value="Portsmouth" <?php echo leadSelected('workshop_speaker_location_interest', 'Portsmouth'); ?>>Portsmouth</option>
                                                <option value="Southampton" <?php echo leadSelected('workshop_speaker_location_interest', 'Southampton'); ?>>Southampton</option>
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label>Year of Experience as Public Speaker*</label>
                                            <input type="text" name="workshop_speaker_experience" placeholder="e.g. 5 years" value="<?php echo leadValue('workshop_speaker_experience'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Experience Range*</label>
                                        <div class="radio-group">
                                            <label><input type="radio" name="workshop_speaker_experience_range" value="1-3" <?php echo leadRadioChecked('workshop_speaker_experience_range', '1-3'); ?>>1-3</label>
                                            <label><input type="radio" name="workshop_speaker_experience_range" value="3-5" <?php echo leadRadioChecked('workshop_speaker_experience_range', '3-5'); ?>>3-5</label>
                                            <label><input type="radio" name="workshop_speaker_experience_range" value="5-10" <?php echo leadRadioChecked('workshop_speaker_experience_range', '5-10'); ?>>5-10</label>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Mention Title of Your Talk*</label>
                                        <input type="text" name="workshop_speaker_talk_title" value="<?php echo leadValue('workshop_speaker_talk_title'); ?>">
                                    </div>
                                    <div class="form-group">
                                        <label>Describe your talk session*</label>
                                        <textarea name="workshop_speaker_talk_description"><?php echo leadValue('workshop_speaker_talk_description'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Describe your business profile*</label>
                                        <textarea name="workshop_speaker_business_profile"><?php echo leadValue('workshop_speaker_business_profile'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Speaker Bio*</label>
                                        <textarea name="workshop_speaker_bio"><?php echo leadValue('workshop_speaker_bio'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Take Away or Key Learning for Audience from Session*</label>
                                        <textarea name="workshop_speaker_takeaway"><?php echo leadValue('workshop_speaker_takeaway'); ?></textarea>
                                    </div>
                                </div>
                                <div class="interest-section" data-interest="Keynote Panelist" style="display:none;">
                                    <h4 class="section-heading">Speaker Registration</h4>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>First Name*</label>
                                            <input type="text" name="panelist_first_name" value="<?php echo leadValue('panelist_first_name'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Last Name*</label>
                                            <input type="text" name="panelist_last_name" value="<?php echo leadValue('panelist_last_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Email*</label>
                                            <input type="email" name="panelist_email" value="<?php echo leadValue('panelist_email'); ?>">
                                        </div>
                                        <div class="form-group country-phone-row">
                                            <label>Mobile number*</label>
                                            <div class="country-phone">
                                                <select name="panelist_phone_cc" class="country-code-select">
                                                    <option value="+44" <?php echo leadSelected('panelist_phone_cc', '+44'); ?>>+44</option>
                                                    <option value="+1" <?php echo leadSelected('panelist_phone_cc', '+1'); ?>>+1</option>
                                                    <option value="+91" <?php echo leadSelected('panelist_phone_cc', '+91'); ?>>+91</option>
                                                    <option value="+971" <?php echo leadSelected('panelist_phone_cc', '+971'); ?>>+971</option>
                                                    <option value="+61" <?php echo leadSelected('panelist_phone_cc', '+61'); ?>>+61</option>
                                                </select>
                                                <input type="tel" name="panelist_phone" placeholder="Mobile number" value="<?php echo leadValue('panelist_phone'); ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>LinkedIn Profile Link*</label>
                                            <input type="url" name="panelist_linkedin" value="<?php echo leadValue('panelist_linkedin'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Business Name*</label>
                                            <input type="text" name="panelist_business_name" value="<?php echo leadValue('panelist_business_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Your Corporate Title*</label>
                                            <input type="text" name="panelist_corporate_title" value="<?php echo leadValue('panelist_corporate_title'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Business LinkedIn Page or Website*</label>
                                            <input type="url" name="panelist_business_page" value="<?php echo leadValue('panelist_business_page'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Select Location of Interest*</label>
                                            <select name="panelist_location_interest">
                                                <option value="Basingstoke" <?php echo leadSelected('panelist_location_interest', 'Basingstoke'); ?>>Basingstoke</option>
                                                <option value="Birmingham" <?php echo leadSelected('panelist_location_interest', 'Birmingham'); ?>>Birmingham</option>
                                                <option value="Bournemouth" <?php echo leadSelected('panelist_location_interest', 'Bournemouth'); ?>>Bournemouth</option>
                                                <option value="Cardiff" <?php echo leadSelected('panelist_location_interest', 'Cardiff'); ?>>Cardiff</option>
                                                <option value="Dubai" <?php echo leadSelected('panelist_location_interest', 'Dubai'); ?>>Dubai</option>
                                                <option value="Edinburgh" <?php echo leadSelected('panelist_location_interest', 'Edinburgh'); ?>>Edinburgh</option>
                                                <option value="London" <?php echo leadSelected('panelist_location_interest', 'London'); ?>>London</option>
                                                <option value="Manchester" <?php echo leadSelected('panelist_location_interest', 'Manchester'); ?>>Manchester</option>
                                                <option value="Milton Keynes" <?php echo leadSelected('panelist_location_interest', 'Milton Keynes'); ?>>Milton Keynes</option>
                                                <option value="Mumbai" <?php echo leadSelected('panelist_location_interest', 'Mumbai'); ?>>Mumbai</option>
                                                <option value="Portsmouth" <?php echo leadSelected('panelist_location_interest', 'Portsmouth'); ?>>Portsmouth</option>
                                                <option value="Southampton" <?php echo leadSelected('panelist_location_interest', 'Southampton'); ?>>Southampton</option>
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label>Year of Experience as Public Speaker*</label>
                                            <input type="text" name="panelist_experience" placeholder="e.g. 5 years" value="<?php echo leadValue('panelist_experience'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Experience Range*</label>
                                        <div class="radio-group">
                                            <label><input type="radio" name="panelist_experience_range" value="1-3" <?php echo leadRadioChecked('panelist_experience_range', '1-3'); ?>>1-3</label>
                                            <label><input type="radio" name="panelist_experience_range" value="3-5" <?php echo leadRadioChecked('panelist_experience_range', '3-5'); ?>>3-5</label>
                                            <label><input type="radio" name="panelist_experience_range" value="5-10" <?php echo leadRadioChecked('panelist_experience_range', '5-10'); ?>>5-10</label>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Mention Title of Your Talk*</label>
                                        <input type="text" name="panelist_talk_title" value="<?php echo leadValue('panelist_talk_title'); ?>">
                                    </div>
                                    <div class="form-group">
                                        <label>Describe your talk session*</label>
                                        <textarea name="panelist_talk_description"><?php echo leadValue('panelist_talk_description'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Describe your business profile*</label>
                                        <textarea name="panelist_business_profile"><?php echo leadValue('panelist_business_profile'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Speaker Bio*</label>
                                        <textarea name="panelist_bio"><?php echo leadValue('panelist_bio'); ?></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label>Take Away or Key Learning for Audience from Session*</label>
                                        <textarea name="panelist_takeaway"><?php echo leadValue('panelist_takeaway'); ?></textarea>
                                    </div>
                                </div>
                                <div class="interest-section" data-interest="Pitch Investor" style="display:none;">
                                    <h4 class="section-heading">Pitch Investor Registration</h4>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>First Name*</label>
                                            <input type="text" name="investor_first_name" value="<?php echo leadValue('investor_first_name'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Last Name*</label>
                                            <input type="text" name="investor_last_name" value="<?php echo leadValue('investor_last_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Email*</label>
                                            <input type="email" name="investor_email" value="<?php echo leadValue('investor_email'); ?>">
                                        </div>
                                        <div class="form-group country-phone-row">
                                            <label>Mobile number*</label>
                                            <div class="country-phone">
                                                <select name="investor_phone_cc" class="country-code-select">
                                                    <option value="+44" <?php echo leadSelected('investor_phone_cc', '+44'); ?>>+44</option>
                                                    <option value="+1" <?php echo leadSelected('investor_phone_cc', '+1'); ?>>+1</option>
                                                    <option value="+91" <?php echo leadSelected('investor_phone_cc', '+91'); ?>>+91</option>
                                                    <option value="+971" <?php echo leadSelected('investor_phone_cc', '+971'); ?>>+971</option>
                                                    <option value="+61" <?php echo leadSelected('investor_phone_cc', '+61'); ?>>+61</option>
                                                </select>
                                                <input type="tel" name="investor_phone" placeholder="Mobile number" value="<?php echo leadValue('investor_phone'); ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>LinkedIn profile link*</label>
                                            <input type="url" name="investor_linkedin" value="<?php echo leadValue('investor_linkedin'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Business Name*</label>
                                            <input type="text" name="investor_business_name" value="<?php echo leadValue('investor_business_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Business LinkedIn page or website*</label>
                                            <input type="url" name="investor_business_page" value="<?php echo leadValue('investor_business_page'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Describe your business profile*</label>
                                            <textarea name="investor_business_profile"><?php echo leadValue('investor_business_profile'); ?></textarea>
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Investment amount you are seeking*</label>
                                            <input type="text" name="investor_amount" value="<?php echo leadValue('investor_amount'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Describe your proposal*</label>
                                            <textarea name="investor_proposal"><?php echo leadValue('investor_proposal'); ?></textarea>
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>What's in it for investors*</label>
                                            <textarea name="investor_pitch_value"><?php echo leadValue('investor_pitch_value'); ?></textarea>
                                        </div>
                                        <div class="form-group">
                                            <label>How you are going to use investment?*</label>
                                            <textarea name="investor_use_investment"><?php echo leadValue('investor_use_investment'); ?></textarea>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Select location of interest*</label>
                                        <select name="investor_location_interest">
                                            <option value="Basingstoke" <?php echo leadSelected('investor_location_interest', 'Basingstoke'); ?>>Basingstoke</option>
                                            <option value="Birmingham" <?php echo leadSelected('investor_location_interest', 'Birmingham'); ?>>Birmingham</option>
                                            <option value="Bournemouth" <?php echo leadSelected('investor_location_interest', 'Bournemouth'); ?>>Bournemouth</option>
                                            <option value="Cardiff" <?php echo leadSelected('investor_location_interest', 'Cardiff'); ?>>Cardiff</option>
                                            <option value="Dubai" <?php echo leadSelected('investor_location_interest', 'Dubai'); ?>>Dubai</option>
                                            <option value="Edinburgh" <?php echo leadSelected('investor_location_interest', 'Edinburgh'); ?>>Edinburgh</option>
                                            <option value="London" <?php echo leadSelected('investor_location_interest', 'London'); ?>>London</option>
                                            <option value="Manchester" <?php echo leadSelected('investor_location_interest', 'Manchester'); ?>>Manchester</option>
                                            <option value="Milton Keynes" <?php echo leadSelected('investor_location_interest', 'Milton Keynes'); ?>>Milton Keynes</option>
                                            <option value="Mumbai" <?php echo leadSelected('investor_location_interest', 'Mumbai'); ?>>Mumbai</option>
                                            <option value="Portsmouth" <?php echo leadSelected('investor_location_interest', 'Portsmouth'); ?>>Portsmouth</option>
                                            <option value="Southampton" <?php echo leadSelected('investor_location_interest', 'Southampton'); ?>>Southampton</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="interest-section" data-interest="Partner" style="display:none;">
                                    <h4 class="section-heading">Partner Registration</h4>
                                    <div class="form-group">
                                        <label>Select type of Partner*</label>
                                        <select name="partner_type">
                                            <option value="Video Partner" <?php echo leadSelected('partner_type', 'Video Partner'); ?>>Video Partner</option>
                                            <option value="Ticketing Partner" <?php echo leadSelected('partner_type', 'Ticketing Partner'); ?>>Ticketing Partner</option>
                                            <option value="Security Partner" <?php echo leadSelected('partner_type', 'Security Partner'); ?>>Security Partner</option>
                                            <option value="Advertisement Partner" <?php echo leadSelected('partner_type', 'Advertisement Partner'); ?>>Advertisement Partner</option>
                                            <option value="Next Gen Partner" <?php echo leadSelected('partner_type', 'Next Gen Partner'); ?>>Next Gen Partner</option>
                                            <option value="Networking Partner" <?php echo leadSelected('partner_type', 'Networking Partner'); ?>>Networking Partner</option>
                                            <option value="Media Partner" <?php echo leadSelected('partner_type', 'Media Partner'); ?>>Media Partner</option>
                                            <option value="Photography Partner" <?php echo leadSelected('partner_type', 'Photography Partner'); ?>>Photography Partner</option>
                                            <option value="Digital Card Partner" <?php echo leadSelected('partner_type', 'Digital Card Partner'); ?>>Digital Card Partner</option>
                                            <option value="Print Partner" <?php echo leadSelected('partner_type', 'Print Partner'); ?>>Print Partner</option>
                                            <option value="Virtual Expo Partner" <?php echo leadSelected('partner_type', 'Virtual Expo Partner'); ?>>Virtual Expo Partner</option>
                                            <option value="Other" <?php echo leadSelected('partner_type', 'Other'); ?>>Other</option>
                                        </select>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>First Name*</label>
                                            <input type="text" name="partner_first_name" value="<?php echo leadValue('partner_first_name'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Last Name*</label>
                                            <input type="text" name="partner_last_name" value="<?php echo leadValue('partner_last_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Email*</label>
                                            <input type="email" name="partner_email" value="<?php echo leadValue('partner_email'); ?>">
                                        </div>
                                        <div class="form-group country-phone-row">
                                            <label>Mobile Number*</label>
                                            <div class="country-phone">
                                                <select name="partner_phone_cc" class="country-code-select">
                                                    <option value="+44" <?php echo leadSelected('partner_phone_cc', '+44'); ?>>+44</option>
                                                    <option value="+1" <?php echo leadSelected('partner_phone_cc', '+1'); ?>>+1</option>
                                                    <option value="+91" <?php echo leadSelected('partner_phone_cc', '+91'); ?>>+91</option>
                                                    <option value="+971" <?php echo leadSelected('partner_phone_cc', '+971'); ?>>+971</option>
                                                    <option value="+61" <?php echo leadSelected('partner_phone_cc', '+61'); ?>>+61</option>
                                                </select>
                                                <input type="tel" name="partner_phone" placeholder="Mobile number" value="<?php echo leadValue('partner_phone'); ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Business Name*</label>
                                        <input type="text" name="partner_business_name" value="<?php echo leadValue('partner_business_name'); ?>">
                                    </div>
                                    <div class="form-group">
                                        <label>Specify Services you would like to offer*</label>
                                        <textarea name="partner_services"><?php echo leadValue('partner_services'); ?></textarea>
                                    </div>
                                </div>
                                <div class="interest-section" data-interest="Member" style="display:none;">
                                    <h4 class="section-heading">Member Registration</h4>
                                    <div class="form-group">
                                        <label>Membership type*</label>
                                        <select name="member_type">
                                            <option value="Platinum (£11000)" <?php echo leadSelected('member_type', 'Platinum (£11000)'); ?>>Platinum (£11000)</option>
                                            <option value="Gold (£8000)" <?php echo leadSelected('member_type', 'Gold (£8000)'); ?>>Gold (£8000)</option>
                                            <option value="Silver (£6000)" <?php echo leadSelected('member_type', 'Silver (£6000)'); ?>>Silver (£6000)</option>
                                            <option value="Bronze (£3000)" <?php echo leadSelected('member_type', 'Bronze (£3000)'); ?>>Bronze (£3000)</option>
                                        </select>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>First Name*</label>
                                            <input type="text" name="member_first_name" value="<?php echo leadValue('member_first_name'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Last Name*</label>
                                            <input type="text" name="member_last_name" value="<?php echo leadValue('member_last_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Job Title*</label>
                                            <input type="text" name="member_job_title" value="<?php echo leadValue('member_job_title'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Company name*</label>
                                            <input type="text" name="member_company_name" value="<?php echo leadValue('member_company_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group country-phone-row">
                                            <label>Mobile number*</label>
                                            <div class="country-phone">
                                                <select name="member_phone_cc" class="country-code-select">
                                                    <option value="+44" <?php echo leadSelected('member_phone_cc', '+44'); ?>>+44</option>
                                                    <option value="+1" <?php echo leadSelected('member_phone_cc', '+1'); ?>>+1</option>
                                                    <option value="+91" <?php echo leadSelected('member_phone_cc', '+91'); ?>>+91</option>
                                                    <option value="+971" <?php echo leadSelected('member_phone_cc', '+971'); ?>>+971</option>
                                                    <option value="+61" <?php echo leadSelected('member_phone_cc', '+61'); ?>>+61</option>
                                                </select>
                                                <input type="tel" name="member_phone" placeholder="Mobile number" value="<?php echo leadValue('member_phone'); ?>">
                                            </div>
                                        </div>
                                        <div class="form-group">
                                            <label>Email*</label>
                                            <input type="email" name="member_email" value="<?php echo leadValue('member_email'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>LinkedIn</label>
                                        <input type="url" name="member_linkedin" value="<?php echo leadValue('member_linkedin'); ?>">
                                    </div>
                                    <div class="form-group">
                                        <label>Where did you hear about the show?*</label>
                                        <select name="member_hear_about">
                                            <option value="Google or Search Engine" <?php echo leadSelected('member_hear_about', 'Google or Search Engine'); ?>>Google or Search Engine</option>
                                            <option value="Facebook" <?php echo leadSelected('member_hear_about', 'Facebook'); ?>>Facebook</option>
                                            <option value="YouTube" <?php echo leadSelected('member_hear_about', 'YouTube'); ?>>YouTube</option>
                                            <option value="Twitter" <?php echo leadSelected('member_hear_about', 'Twitter'); ?>>Twitter</option>
                                            <option value="Instagram" <?php echo leadSelected('member_hear_about', 'Instagram'); ?>>Instagram</option>
                                            <option value="Email" <?php echo leadSelected('member_hear_about', 'Email'); ?>>Email</option>
                                            <option value="Radio" <?php echo leadSelected('member_hear_about', 'Radio'); ?>>Radio</option>
                                            <option value="TV" <?php echo leadSelected('member_hear_about', 'TV'); ?>>TV</option>
                                            <option value="Newspaper" <?php echo leadSelected('member_hear_about', 'Newspaper'); ?>>Newspaper</option>
                                            <option value="Word of mouth" <?php echo leadSelected('member_hear_about', 'Word of mouth'); ?>>Word of mouth</option>
                                            <option value="Other" <?php echo leadSelected('member_hear_about', 'Other'); ?>>Other</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label>Would you be interested in exhibiting or keynote speech opportunities at the show?*</label>
                                        <select name="member_interest_type">
                                            <option value="Yes" <?php echo leadSelected('member_interest_type', 'Yes'); ?>>Yes</option>
                                            <option value="No" <?php echo leadSelected('member_interest_type', 'No'); ?>>No</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label>Please tick any of the following free digital products you are interested in</label>
                                        <div class="checkbox-group">
                                            <label><input type="checkbox" name="member_digital_offerings[]" value="Webinars & Seminars" <?php echo leadCheckboxChecked('member_digital_offerings', 'Webinars & Seminars'); ?>>Webinars & Seminars</label>
                                            <label><input type="checkbox" name="member_digital_offerings[]" value="Workshops" <?php echo leadCheckboxChecked('member_digital_offerings', 'Workshops'); ?>>Workshops</label>
                                            <label><input type="checkbox" name="member_digital_offerings[]" value="E-magazine" <?php echo leadCheckboxChecked('member_digital_offerings', 'E-magazine'); ?>>E-magazine</label>
                                            <label><input type="checkbox" name="member_digital_offerings[]" value="Newsletter" <?php echo leadCheckboxChecked('member_digital_offerings', 'Newsletter'); ?>>Newsletter</label>
                                        </div>
                                    </div>
                                </div>
                                <div class="interest-section" data-interest="Sponsor" style="display:none;">
                                    <h4 class="section-heading">Sponsor Registration</h4>
                                    <div class="form-group">
                                        <label>Select type of sponsor*</label>
                                        <select name="sponsor_type">
                                            <option value="Title" <?php echo leadSelected('sponsor_type', 'Title'); ?>>Title</option>
                                            <option value="Lead" <?php echo leadSelected('sponsor_type', 'Lead'); ?>>Lead</option>
                                            <option value="Promotion" <?php echo leadSelected('sponsor_type', 'Promotion'); ?>>Promotion</option>
                                            <option value="Keynote stage" <?php echo leadSelected('sponsor_type', 'Keynote stage'); ?>>Keynote stage</option>
                                            <option value="Venue" <?php echo leadSelected('sponsor_type', 'Venue'); ?>>Venue</option>
                                            <option value="Networking" <?php echo leadSelected('sponsor_type', 'Networking'); ?>>Networking</option>
                                            <option value="Workshop" <?php echo leadSelected('sponsor_type', 'Workshop'); ?>>Workshop</option>
                                            <option value="Seminar" <?php echo leadSelected('sponsor_type', 'Seminar'); ?>>Seminar</option>
                                            <option value="Media" <?php echo leadSelected('sponsor_type', 'Media'); ?>>Media</option>
                                            <option value="Lanyard" <?php echo leadSelected('sponsor_type', 'Lanyard'); ?>>Lanyard</option>
                                            <option value="Show Bag" <?php echo leadSelected('sponsor_type', 'Show Bag'); ?>>Show Bag</option>
                                            <option value="Show Guide" <?php echo leadSelected('sponsor_type', 'Show Guide'); ?>>Show Guide</option>
                                            <option value="Hospitality" <?php echo leadSelected('sponsor_type', 'Hospitality'); ?>>Hospitality</option>
                                            <option value="Other" <?php echo leadSelected('sponsor_type', 'Other'); ?>>Other</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label>Select your location of sponsorship*</label>
                                        <select name="sponsor_location_interest">
                                            <option value="Basingstoke" <?php echo leadSelected('sponsor_location_interest', 'Basingstoke'); ?>>Basingstoke</option>
                                            <option value="Birmingham" <?php echo leadSelected('sponsor_location_interest', 'Birmingham'); ?>>Birmingham</option>
                                            <option value="Bournemouth" <?php echo leadSelected('sponsor_location_interest', 'Bournemouth'); ?>>Bournemouth</option>
                                            <option value="Cardiff" <?php echo leadSelected('sponsor_location_interest', 'Cardiff'); ?>>Cardiff</option>
                                            <option value="Dubai" <?php echo leadSelected('sponsor_location_interest', 'Dubai'); ?>>Dubai</option>
                                            <option value="Edinburgh" <?php echo leadSelected('sponsor_location_interest', 'Edinburgh'); ?>>Edinburgh</option>
                                            <option value="London" <?php echo leadSelected('sponsor_location_interest', 'London'); ?>>London</option>
                                            <option value="Manchester" <?php echo leadSelected('sponsor_location_interest', 'Manchester'); ?>>Manchester</option>
                                            <option value="Milton Keynes" <?php echo leadSelected('sponsor_location_interest', 'Milton Keynes'); ?>>Milton Keynes</option>
                                            <option value="Mumbai" <?php echo leadSelected('sponsor_location_interest', 'Mumbai'); ?>>Mumbai</option>
                                            <option value="Portsmouth" <?php echo leadSelected('sponsor_location_interest', 'Portsmouth'); ?>>Portsmouth</option>
                                            <option value="Southampton" <?php echo leadSelected('sponsor_location_interest', 'Southampton'); ?>>Southampton</option>
                                        </select>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>First Name*</label>
                                            <input type="text" name="sponsor_first_name" value="<?php echo leadValue('sponsor_first_name'); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label>Last Name*</label>
                                            <input type="text" name="sponsor_last_name" value="<?php echo leadValue('sponsor_last_name'); ?>">
                                        </div>
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group">
                                            <label>Email*</label>
                                            <input type="email" name="sponsor_email" value="<?php echo leadValue('sponsor_email'); ?>">
                                        </div>
                                        <div class="form-group country-phone-row">
                                            <label>Mobile number*</label>
                                            <div class="country-phone">
                                                <select name="sponsor_phone_cc" class="country-code-select">
                                                    <option value="+44" <?php echo leadSelected('sponsor_phone_cc', '+44'); ?>>+44</option>
                                                    <option value="+1" <?php echo leadSelected('sponsor_phone_cc', '+1'); ?>>+1</option>
                                                    <option value="+91" <?php echo leadSelected('sponsor_phone_cc', '+91'); ?>>+91</option>
                                                    <option value="+971" <?php echo leadSelected('sponsor_phone_cc', '+971'); ?>>+971</option>
                                                    <option value="+61" <?php echo leadSelected('sponsor_phone_cc', '+61'); ?>>+61</option>
                                                </select>
                                                <input type="tel" name="sponsor_phone" placeholder="Mobile number" value="<?php echo leadValue('sponsor_phone'); ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label>Business name*</label>
                                        <input type="text" name="sponsor_business_name" value="<?php echo leadValue('sponsor_business_name'); ?>">
                                    </div>
                                    <div class="form-group">
                                        <label>Specify your objective from the sponsorship*</label>
                                        <textarea name="sponsor_objective"><?php echo leadValue('sponsor_objective'); ?></textarea>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <?php if (!$is_read_only_view): ?>
                            <button type="submit" class="btn-primary">💾 Save Profile Changes</button>
                        <?php endif; ?>
                    </form>
                </div>
            </div>

            <!-- RIGHT COLUMN: BILLING HUB & BADGE CENTER -->
            <div>
                <div class="billing-section">
                    <h3>💳 Event Billing Hub</h3>

                    <div class="billing-card billing-hub-card">
                        <?php if (!empty($payment_status)): ?>
                            <div class="billing-status-row">
                                <span>Status</span>
                                <strong><?php echo htmlspecialchars($payment_status); ?></strong>
                            </div>
                        <?php endif; ?>

                        <div class="billing-card-badge">
                            Billing Options
                        </div>

                        <p class="billing-card-description">
                            Choose your role-specific billing path below. If you have agreed a custom price with the team, select "Other" and open the SumUp checkout window.
                        </p>

                        <div class="form-group">
                            <label for="billingRoleSelect">Billing pathway</label>
                            <select id="billingRoleSelect" class="billing-select">
                                <option value="" disabled <?php echo $selected_billing_role === '' ? 'selected' : ''; ?>>Select a billing option</option>
                                <option value="exhibitor" <?php echo $selected_billing_role === 'exhibitor' ? 'selected' : ''; ?>>Exhibitor</option>
                                <option value="speaker" <?php echo $selected_billing_role === 'speaker' ? 'selected' : ''; ?>>Speaker</option>
                                <option value="vip_delegate" <?php echo $selected_billing_role === 'vip_delegate' ? 'selected' : ''; ?>>VIP Delegate</option>
                                <option value="pitch_investor" <?php echo $selected_billing_role === 'pitch_investor' ? 'selected' : ''; ?>>Pitch Investor</option>
                                <option value="sponsor" <?php echo $selected_billing_role === 'sponsor' ? 'selected' : ''; ?>>Sponsor</option>
                                <option value="partner" <?php echo $selected_billing_role === 'partner' ? 'selected' : ''; ?>>Partner</option>
                                <option value="member" <?php echo $selected_billing_role === 'member' ? 'selected' : ''; ?>>Member</option>
                                <option value="other" <?php echo $selected_billing_role === 'other' ? 'selected' : ''; ?>>Other</option>
                                <option value="not_applicable" <?php echo $selected_billing_role === 'not_applicable' ? 'selected' : ''; ?>>Not Applicable</option>
                            </select>
                        </div>

                        <div id="exhibitorSubmenu" class="billing-submenu" style="display:none;">
                            <label for="exhibitorLocationSelect">Exhibitor location</label>
                            <select id="exhibitorLocationSelect" class="billing-select">
                                <option value="" disabled selected>Select location</option>
                                <?php foreach ($location_packages as $location => $url): ?>
                                    <option value="<?php echo htmlspecialchars($location); ?>" <?php echo $selected_exhibitor_location === $location ? 'selected' : ''; ?>><?php echo htmlspecialchars($location); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="billing-note">Open the stand package page in a light window for your selected location.</p>
                        </div>

                        <div id="speakerSubmenu" class="billing-submenu" style="display:none;">
                            <label for="speakerTypeSelect">Speaker type</label>
                            <select id="speakerTypeSelect" class="billing-select">
                                <option value="" disabled selected>Select speaker role</option>
                                <?php foreach ($speaker_roles as $speaker_role): ?>
                                    <option value="<?php echo htmlspecialchars($speaker_role); ?>" <?php echo $selected_speaker_type === $speaker_role ? 'selected' : ''; ?>><?php echo htmlspecialchars($speaker_role); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="billing-note">Access the speaker package page for the selected role.</p>
                        </div>

                        <div id="vipDelegateSubmenu" class="billing-submenu" style="display:none;">
                            <label for="vipLocationSelect">VIP Delegate city</label>
                            <select id="vipLocationSelect" class="billing-select">
                                <option value="" disabled selected>Select city</option>
                                <?php foreach ($vip_delegate_links as $city => $url): ?>
                                    <option value="<?php echo htmlspecialchars($city); ?>" <?php echo $selected_vip_location === $city ? 'selected' : ''; ?>><?php echo htmlspecialchars($city); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="billing-note">Open the VIP delegate ticket link for your city.</p>
                        </div>

                        <div id="genericRoleSubmenu" class="billing-submenu" style="display:none;">
                            <p class="billing-note">
                                If you are a Pitch Investor, Sponsor, Partner, or Member, our team will assign the correct package or payment link to your account.
                            </p>
                        </div>

                        <div id="otherSubmenu" class="billing-submenu" style="display:none;">
                            <p class="billing-note">
                                Use the custom SumUp link assigned by your account manager to complete payment for your agreed rate.
                            </p>
                            <?php if (!empty($sumup_link)): ?>
                                <div class="billing-sumup-link">
                                    <a href="<?php echo htmlspecialchars($sumup_link); ?>" target="_blank" rel="noopener noreferrer">
                                        Open saved SumUp payment link
                                    </a>
                                </div>
                            <?php else: ?>
                                <div class="billing-sumup-placeholder">
                                    No SumUp link has been assigned yet. Please request your sales rep to paste it in the CRM.
                                </div>
                            <?php endif; ?>
                        </div>

                        <div id="notApplicableSubmenu" class="billing-submenu" style="display:none;">
                            <p class="billing-note">No billing action is required at this time.</p>
                        </div>

                        <button type="button" id="billingActionButton" class="btn-checkout" style="display:none;"></button>
                    </div>

                    <div id="billingLightboxOverlay" class="lightbox-overlay" style="display:none;">
                        <div class="lightbox-content">
                            <button type="button" id="billingLightboxClose" class="lightbox-close">×</button>
                            <iframe id="billingLightboxFrame" src="" frameborder="0" sandbox="allow-forms allow-scripts allow-same-origin allow-popups" loading="lazy"></iframe>
                        </div>
                    </div>
                </div>

                <div class="badge-section">
                    <h3>🎫 Event Badge Generator</h3>

                    <?php if ($profile_pic): ?>
                        <div class="badge-preview">
                            <img src="<?php echo htmlspecialchars($profile_pic); ?>" 
                                 alt="Profile Picture">
                        </div>

                        <div class="badge-actions">
                            <button type="button" class="btn-primary" onclick="uploadProfilePic()">
                                📸 Change Photo
                            </button>
                            <button type="button" class="btn-primary" onclick="generateBadge()">
                                🎫 Download Badge
                            </button>
                        </div>
                    <?php else: ?>
                        <p style="color: #666; margin-bottom: 20px; font-size: 13px;">
                            Upload a profile photo to generate your event badge with your role automatically stamped.
                        </p>

                        <div class="badge-upload-area" id="uploadArea" ondrop="handleDrop(event)" 
                             ondragover="handleDragOver(event)" ondragleave="handleDragLeave(event)">
                            <div class="badge-upload-icon">📸</div>
                            <div class="badge-upload-text">
                                <strong>Click to upload</strong> or drag and drop<br>
                                JPG, PNG, GIF or WebP (Max 5MB)
                            </div>
                            <input type="file" id="profilePicInput" accept="image/*" 
                                   onchange="uploadFile(this.files[0])">
                        </div>
                    <?php endif; ?>

                    <div style="margin-top: 15px; padding: 15px; background: #f9fafb; border-radius: 4px; font-size: 12px; color: #666; line-height: 1.6;">
                        <strong>📝 Your Badge Details:</strong><br>
                        Name: <?php echo htmlspecialchars($first_name . ' ' . $last_name); ?><br>
                        Company: <?php echo htmlspecialchars($company_name); ?><br>
                        Role: <?php echo htmlspecialchars($role_type); ?><br>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <form id="uploadForm" style="display: none;" method="POST" enctype="multipart/form-data">
        <input type="file" id="hiddenFileInput" name="profile_pic" onchange="submitUpload()">
    </form>

    <script>
        document.getElementById('profileForm').addEventListener('submit', function(e) {
            e.preventDefault();

            const btn = this.querySelector('.btn-primary');
            btn.classList.add('loading');
            btn.disabled = true;

            const formData = new FormData(this);
            formData.append('action', 'update_profile');

            fetch('customer-profile.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                btn.classList.remove('loading');
                btn.disabled = false;

                if (data.status === 'success') {
                    showAlert('success', '✅ ' + data.message);
                } else {
                    showAlert('error', '❌ ' + data.message);
                }
            })
            .catch(error => {
                btn.classList.remove('loading');
                btn.disabled = false;
                showAlert('error', '❌ Network error. Please try again.');
            });
        });

        const uploadArea = document.getElementById('uploadArea');

        if (uploadArea) {
            uploadArea.addEventListener('click', () => {
                document.getElementById('profilePicInput').click();
            });
        }

        function handleDragOver(e) {
            e.preventDefault();
            e.stopPropagation();
            if (uploadArea) uploadArea.classList.add('dragover');
        }

        function handleDragLeave(e) {
            e.preventDefault();
            e.stopPropagation();
            if (uploadArea) uploadArea.classList.remove('dragover');
        }

        function handleDrop(e) {
            e.preventDefault();
            e.stopPropagation();
            if (uploadArea) uploadArea.classList.remove('dragover');

            const files = e.dataTransfer.files;
            if (files.length > 0) {
                uploadFile(files[0]);
            }
        }

        function uploadProfilePic() {
            document.getElementById('profilePicInput').click();
        }

        function uploadFile(file) {
            if (!file) return;

            const input = document.getElementById('hiddenFileInput');
            const dt = new DataTransfer();
            dt.items.add(file);
            input.files = dt.files;

            setTimeout(() => submitUpload(), 100);
        }

        function submitUpload() {
            document.getElementById('uploadForm').submit();
        }

        function autoResizeTextarea(textarea) {
            textarea.style.height = 'auto';
            textarea.style.height = textarea.scrollHeight + 'px';
        }

        document.querySelectorAll('textarea.auto-expand').forEach(textarea => {
            textarea.addEventListener('input', () => autoResizeTextarea(textarea));
            autoResizeTextarea(textarea);
        });

        function generateBadge() {
            const btn = event.target;
            btn.disabled = true;
            btn.textContent = '⏳ Generating...';

            fetch('customer-profile.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: 'action=generate_badge'
            })
            .then(response => {
                if (response.ok) {
                    return response.blob().then(blob => {
                        const url = window.URL.createObjectURL(blob);
                        const a = document.createElement('a');
                        a.href = url;
                        a.download = 'event-badge.jpg';
                        document.body.appendChild(a);
                        a.click();
                        window.URL.revokeObjectURL(url);
                        document.body.removeChild(a);
                    });
                } else {
                    return response.json().then(data => {
                        throw new Error(data.message || 'Badge generation failed');
                    });
                }
            })
            .catch(error => {
                showAlert('error', '❌ ' + error.message);
            })
            .finally(() => {
                btn.disabled = false;
                btn.textContent = '🎫 Download Badge';
            });
        }

        // --- Multi-select helper ---
        function initMultiSelect({ wrapperId, inputId, dropdownId, hiddenId, placeholder, sectionContainerId }) {
            const wrapper = document.getElementById(wrapperId);
            if (!wrapper) return;

            const input = document.getElementById(inputId);
            const dropdown = document.getElementById(dropdownId);
            const hidden = document.getElementById(hiddenId);

            function getChecked() {
                return Array.from(dropdown.querySelectorAll('input[type="checkbox"]'))
                    .filter(ch => ch.checked)
                    .map(ch => ch.value);
            }

            function toggleInterestSections(selected) {
                if (!sectionContainerId) return;
                const sectionContainer = document.getElementById(sectionContainerId);
                if (!sectionContainer) return;

                sectionContainer.querySelectorAll('.interest-section').forEach(section => {
                    section.style.display = selected.includes(section.dataset.interest) ? 'block' : 'none';
                });
            }

            function renderSelection() {
                const vals = getChecked();
                input.innerHTML = '';
                if (vals.length === 0) {
                    const ph = document.createElement('span');
                    ph.className = 'placeholder';
                    ph.textContent = placeholder;
                    input.appendChild(ph);
                } else {
                    const text = document.createElement('span');
                    text.textContent = vals.join(', ');
                    input.appendChild(text);
                }
                hidden.value = vals.join(', ');
                toggleInterestSections(vals);
            }

            (function initFromServer() {
                try {
                    const pre = JSON.parse(wrapper.getAttribute('data-selected') || '[]');
                    if (Array.isArray(pre) && pre.length) {
                        const checks = dropdown.querySelectorAll('input[type="checkbox"]');
                        checks.forEach(ch => {
                            if (pre.includes(ch.value.toLowerCase())) ch.checked = true;
                        });
                    }
                } catch (e) {}
                renderSelection();
            })();

            input.addEventListener('click', (e) => {
                e.stopPropagation();
                dropdown.style.display = dropdown.style.display === 'none' ? 'block' : 'none';
            });

            dropdown.addEventListener('click', (e) => {
                const row = e.target.closest('.ms-option');
                if (!row) return;

                const checkbox = row.querySelector('input[type="checkbox"]');
                if (!checkbox) return;

                if (e.target !== checkbox) {
                    checkbox.checked = !checkbox.checked;
                }
                renderSelection();
            });

            document.addEventListener('click', (e) => {
                if (!wrapper.contains(e.target)) {
                    dropdown.style.display = 'none';
                }
            });
        }

        initMultiSelect({
            wrapperId: 'locationSelect',
            inputId: 'multiInput',
            dropdownId: 'multiDropdown',
            hiddenId: 'show_location_input',
            placeholder: 'Select one or more locations...'
        });

        initMultiSelect({
            wrapperId: 'interestedSelect',
            inputId: 'interestedInput',
            dropdownId: 'interestedDropdown',
            hiddenId: 'interested_in_input',
            placeholder: 'Select one or more interests...',
            sectionContainerId: 'interestSections'
        });

        function syncShowNameFromLocationInterest() {
            const showNameInput = document.getElementById('show_name_input');
            if (!showNameInput) return;

            const locationSelects = document.querySelectorAll('select[name$="_location_interest"]');
            locationSelects.forEach(select => {
                select.addEventListener('change', () => {
                    if (select.value && select.value.trim() !== '') {
                        showNameInput.value = select.value.trim();
                    }
                });
            });
        }

        syncShowNameFromLocationInterest();

        const billingConfig = {
            customSumupLink: <?php echo json_encode($sumup_link, JSON_HEX_TAG); ?>,
            vipDelegateLinks: <?php echo json_encode($vip_delegate_links, JSON_HEX_TAG); ?>,
            speakerPackagesUrl: 'https://b2bgrowthexpo.com/speaker-packages/'
        };

        const roleSelect = document.getElementById('billingRoleSelect');
        const exhibitorSubmenu = document.getElementById('exhibitorSubmenu');
        const speakerSubmenu = document.getElementById('speakerSubmenu');
        const vipDelegateSubmenu = document.getElementById('vipDelegateSubmenu');
        const genericRoleSubmenu = document.getElementById('genericRoleSubmenu');
        const otherSubmenu = document.getElementById('otherSubmenu');
        const notApplicableSubmenu = document.getElementById('notApplicableSubmenu');
        const actionButton = document.getElementById('billingActionButton');
        const lightboxOverlay = document.getElementById('billingLightboxOverlay');
        const lightboxFrame = document.getElementById('billingLightboxFrame');
        const lightboxClose = document.getElementById('billingLightboxClose');
        const exhibitorLocationSelect = document.getElementById('exhibitorLocationSelect');
        const speakerTypeSelect = document.getElementById('speakerTypeSelect');
        const vipLocationSelect = document.getElementById('vipLocationSelect');

        function hideAllBillingSubmenus() {
            [exhibitorSubmenu, speakerSubmenu, vipDelegateSubmenu, genericRoleSubmenu, otherSubmenu, notApplicableSubmenu].forEach(node => {
                if (node) node.style.display = 'none';
            });
            actionButton.style.display = 'none';
        }

        function openLightbox(url) {
            if (!url) {
                showAlert('error', '❌ No payment link is configured for this option yet.');
                return;
            }
            const popup = window.open(url, 'BillingPopup', 'toolbar=0,location=0,menubar=0,width=1100,height=800');
            if (!popup) {
                showAlert('error', '❌ Popup blocked. Please allow popups and try again.');
            }
        }

        function closeLightbox() {
            if (lightboxOverlay) {
                lightboxFrame.src = '';
                lightboxOverlay.style.display = 'none';
            }
        }

        function updateActionButton(label, url) {
            actionButton.textContent = label;
            actionButton.style.display = 'inline-block';
            actionButton.onclick = () => openLightbox(url);
        }

        function handleRoleChange() {
            hideAllBillingSubmenus();
            const role = roleSelect.value;
            if (role === 'exhibitor') {
                exhibitorSubmenu.style.display = 'block';
                if (exhibitorLocationSelect.value) {
                    const exhibitorUrl = {
                        <?php foreach ($location_packages as $location => $url): ?>
                        '<?php echo addslashes($location); ?>': '<?php echo addslashes($url); ?>',
                        <?php endforeach; ?>
                    }[exhibitorLocationSelect.value] || '';
                    updateActionButton('🎪 Open Stand Packages', exhibitorUrl);
                }
            } else if (role === 'speaker') {
                speakerSubmenu.style.display = 'block';
                if (speakerTypeSelect.value) {
                    updateActionButton('📋 Open Speaker Packages', billingConfig.speakerPackagesUrl);
                }
            } else if (role === 'vip_delegate') {
                vipDelegateSubmenu.style.display = 'block';
                if (vipLocationSelect.value) {
                    const url = billingConfig.vipDelegateLinks[vipLocationSelect.value] || '';
                    updateActionButton('👑 Open VIP Ticket', url);
                }
            } else if (['pitch_investor', 'sponsor', 'partner', 'member'].includes(role)) {
                genericRoleSubmenu.style.display = 'block';
                updateActionButton('✉️ Contact Account Manager', 'mailto:support@b2bgrowthexpo.com');
            } else if (role === 'other') {
                otherSubmenu.style.display = 'block';
                if (billingConfig.customSumupLink) {
                    updateActionButton('🛒 Open SumUp Checkout', billingConfig.customSumupLink);
                } else {
                    actionButton.style.display = 'none';
                }
            } else if (role === 'not_applicable') {
                notApplicableSubmenu.style.display = 'block';
            }
        }

        if (roleSelect) {
            roleSelect.addEventListener('change', handleRoleChange);
        }

        if (exhibitorLocationSelect) {
            exhibitorLocationSelect.addEventListener('change', () => {
                if (exhibitorLocationSelect.value) {
                    const exhibitorUrl = {
                        <?php foreach ($location_packages as $location => $url): ?>
                        '<?php echo addslashes($location); ?>': '<?php echo addslashes($url); ?>',
                        <?php endforeach; ?>
                    }[exhibitorLocationSelect.value] || '';
                    updateActionButton('🎪 Open Stand Packages', exhibitorUrl);
                }
            });
        }

        if (speakerTypeSelect) {
            speakerTypeSelect.addEventListener('change', () => {
                if (speakerTypeSelect.value) {
                    updateActionButton('📋 Open Speaker Packages', billingConfig.speakerPackagesUrl);
                }
            });
        }

        if (vipLocationSelect) {
            vipLocationSelect.addEventListener('change', () => {
                if (vipLocationSelect.value) {
                    const url = billingConfig.vipDelegateLinks[vipLocationSelect.value] || '';
                    updateActionButton('👑 Open VIP Ticket', url);
                }
            });
        }

        if (lightboxClose) {
            lightboxClose.addEventListener('click', closeLightbox);
        }

        if (lightboxOverlay) {
            lightboxOverlay.addEventListener('click', (event) => {
                if (event.target === lightboxOverlay) {
                    closeLightbox();
                }
            });
        }

        if (roleSelect && roleSelect.value) {
            handleRoleChange();
        }

        function showAlert(type, message) {
            const alertDiv = document.createElement('div');
            alertDiv.className = `alert ${type}`;
            alertDiv.textContent = message;

            const container = document.querySelector('.container');
            container.insertBefore(alertDiv, container.firstChild);

            setTimeout(() => {
                alertDiv.remove();
            }, 5000);
        }

        function logout() {
            if (confirm('Are you sure you want to logout?')) {
                window.location.href = './logout.php';
            }
        }

        (function enforceReadOnlyView() {
            const isReadOnly = <?php echo $is_read_only_view ? 'true' : 'false'; ?>;
            if (!isReadOnly) {
                return;
            }

            const interactiveSelectors = [
                'a',
                'button',
                'input',
                'textarea',
                'select',
                'label',
                '[onclick]',
                '[href]'
            ].join(',');

            document.querySelectorAll(interactiveSelectors).forEach((element) => {
                if (element.tagName === 'A') {
                    element.dataset.href = element.getAttribute('href') || '';
                    element.removeAttribute('href');
                }

                if (['BUTTON', 'INPUT', 'TEXTAREA', 'SELECT'].includes(element.tagName)) {
                    element.disabled = true;
                }

                element.style.pointerEvents = 'none';
                element.style.cursor = 'default';
                element.setAttribute('aria-disabled', 'true');
                if (element.tabIndex >= 0) {
                    element.tabIndex = -1;
                }
            });
        })();
    </script>

    <style>
        .upload-zone {
            border: 2px dashed #ddd;
            border-radius: 6px;
            padding: 40px 20px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .upload-zone:hover {
            border-color: #667eea;
            background: rgba(102, 126, 234, 0.05);
        }

        .upload-zone input[type="file"] {
            display: none;
        }

        .upload-icon {
            font-size: 48px;
            margin-bottom: 10px;
        }

        .upload-text {
            color: #666;
            font-size: 14px;
        }

        .upload-subtext {
            color: #999;
            font-size: 12px;
            margin-top: 5px;
        }

        .btn {
            display: inline-block;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 12px 24px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
            font-size: 14px;
            transition: all 0.3s ease;
        }

        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.3);
        }

        .btn:active {
            transform: translateY(0);
        }

        .btn-secondary {
            background: #e5e7eb;
            color: #333;
        }

        .btn-secondary:hover {
            background: #d1d5db;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
        }

        .button-group {
            display: flex;
            gap: 10px;
            margin-top: 20px;
        }

        .status-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .status-item {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 6px;
            border-left: 4px solid #667eea;
        }

        .status-label {
            font-size: 12px;
            color: #666;
            text-transform: uppercase;
            font-weight: 600;
            margin-bottom: 5px;
        }

        .status-value {
            font-size: 18px;
            font-weight: 700;
            color: #333;
        }

        .materials-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
        }

        .material-card {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 6px;
            text-align: center;
            border: 1px solid #e5e7eb;
            transition: all 0.3s ease;
        }

        .material-card:hover {
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
            transform: translateY(-2px);
        }

        .material-icon {
            font-size: 40px;
            margin-bottom: 10px;
        }

        .material-title {
            font-weight: 600;
            color: #333;
            margin-bottom: 10px;
        }

        .material-desc {
            font-size: 12px;
            color: #666;
            margin-bottom: 15px;
        }

        .download-btn {
            display: inline-block;
            background: #667eea;
            color: white;
            padding: 8px 16px;
            border-radius: 4px;
            text-decoration: none;
            font-size: 12px;
            font-weight: 600;
            transition: all 0.3s ease;
        }

        .download-btn:hover {
            background: #764ba2;
        }

    </style>
</body>
</html>
