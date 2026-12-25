<?php
/**
 * CRM Staff Dashboard - Simplified with Google Sheets iframe embed
 * Lead management with AJAX interactions, integrated Google Sheets display
 * For: B2B Growth Expo CRM (Local Testing)
 */

session_start();

require_once 'config.php';
require_once 'db.php';
require_once __DIR__ . '/lib/messaging.php';

function parseCampaignRecipientRows(string $filePath): array {
    $rows = [];
    $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    if ($extension !== 'csv') {
        return $rows;
    }

    $handle = fopen($filePath, 'rb');
    if ($handle === false) {
        return $rows;
    }

    $headers = null;
    while (($row = fgetcsv($handle)) !== false) {
        if ($headers === null) {
            $headers = array_map(fn($value) => strtolower(trim((string)$value)), $row);
            continue;
        }

        $normalized = [];
        foreach ($headers as $index => $header) {
            $normalized[$header] = trim((string)($row[$index] ?? ''));
        }

        $matchedEmail = '';
        foreach (['email', 'emails', 'recipient_email', 'contact_email'] as $candidate) {
            if (!empty($normalized[$candidate]) && filter_var($normalized[$candidate], FILTER_VALIDATE_EMAIL)) {
                $matchedEmail = $normalized[$candidate];
                break;
            }
        }

        if ($matchedEmail === '' && isset($row[0]) && filter_var(trim((string)$row[0]), FILTER_VALIDATE_EMAIL)) {
            $matchedEmail = trim((string)$row[0]);
        }

        if ($matchedEmail === '') {
            continue;
        }

        $fullName = $normalized['full_name'] ?? $normalized['name'] ?? $normalized['full name'] ?? '';
        if ($fullName === '' && isset($normalized['first_name'], $normalized['last_name'])) {
            $fullName = trim($normalized['first_name'] . ' ' . $normalized['last_name']);
        }

        $status = strtolower($normalized['status'] ?? 'fresh');
        if (!in_array($status, ['fresh', 'contacted', 'converted'], true)) {
            $status = 'fresh';
        }

        $rows[] = [
            'email_count' => 1,
            'full_name' => $fullName,
            'company' => $normalized['company'] ?? $normalized['company_name'] ?? '',
            'designation' => $normalized['designation'] ?? $normalized['job_title'] ?? '',
            'email' => $matchedEmail,
            'phone' => $normalized['phone'] ?? $normalized['mobile'] ?? $normalized['telephone'] ?? '',
            'campaign' => $normalized['campaign'] ?? 'Expo follow-up invitation',
            'status' => $status,
            'last_interaction_date' => $normalized['last_interaction_date'] ?? $normalized['last_interaction'] ?? $normalized['last_contacted'] ?? ''
        ];
    }

    fclose($handle);
    return $rows;
}

$campaignRecipientUploadMessage = '';
$campaignRecipientCount = 0;
$campaignLeads = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['campaign_recipient_file']) && is_array($_FILES['campaign_recipient_file']) && $_FILES['campaign_recipient_file']['error'] === UPLOAD_ERR_OK) {
    $uploadDir = __DIR__ . '/uploads/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $originalName = basename($_FILES['campaign_recipient_file']['name']);
    $safeName = 'campaign-' . time() . '-' . preg_replace('/[^a-zA-Z0-9._-]/', '-', $originalName);
    $targetPath = $uploadDir . $safeName;

    if (move_uploaded_file($_FILES['campaign_recipient_file']['tmp_name'], $targetPath)) {
        $campaignLeads = parseCampaignRecipientRows($targetPath);
        if (!empty($campaignLeads)) {
            $campaignRecipientUploadMessage = 'Loaded ' . count($campaignLeads) . ' recipient record(s) from ' . htmlspecialchars($originalName) . '.';
            $campaignRecipientCount = count($campaignLeads);
        } else {
            $campaignRecipientUploadMessage = 'No valid email addresses were found. Use a CSV with a header row and an email column.';
        }
    } else {
        $campaignRecipientUploadMessage = 'The recipient list could not be uploaded. Please try again.';
    }
}

// ==================== CSV LEAD IMPORT (admin only) ====================
function importCSVLeadsInline($db, $filePath) {
    $result = ['inserted' => 0, 'skipped' => 0, 'errors' => 0, 'messages' => [], 'inserted_ids' => []];

    $handle = fopen($filePath, 'r');
    if (!$handle) { $result['messages'][] = 'Cannot open file.'; return $result; }

    $headers = fgetcsv($handle);
    if (!$headers) { fclose($handle); $result['messages'][] = 'Empty CSV.'; return $result; }

    // Strip BOM
    $headers[0] = ltrim($headers[0], "\xEF\xBB\xBF");
    $normalizedHeaders = array_map(fn($h) => strtolower(trim(str_replace([' ','-'], '_', $h))), $headers);

    $aliases = [
        'call_attempt'      => ['call_count', 'calls', 'call_attempts'],
        'amount'            => ['amount_incl_vat', 'amount_excl_vat', 'price', 'value', 'deal_value'],
        'sumup_custom_link' => ['sumup_link', 'sumup_url', 'payment_link'],
        'company_name'      => ['company', 'organisation', 'organization'],
        'mobile'            => ['phone', 'phone_number', 'mobile_number', 'cell'],
        'next_followup'     => ['follow_up', 'followup', 'next_follow_up', 'followup_date'],
        'company_website'   => ['website', 'web', 'company_url'],
        'personal_linkedin' => ['personal_linkedin_url', 'linkedin'],
        'company_linkedin'  => ['company_linkedin_url', 'company_li'],
    ];

    $validCols = $db->getTableColumns('crm_leads');
    $skip = ['lead_id', 'created_at', 'updated_at'];
    $dateCols = ['lead_date', 'next_followup', 'last_follow_up_date', 'email_sent_date'];
    $intCols  = ['email_count', 'whatsapp_count', 'call_count', 'call_attempt', 'meeting_booked', 'follow_up_count'];

    $colMap = [];
    foreach ($normalizedHeaders as $i => $h) {
        if (in_array($h, $skip, true)) continue;
        if (in_array($h, $validCols, true)) { $colMap[$i] = $h; continue; }
        foreach ($aliases as $dbCol => $list) {
            if (in_array($h, $list, true)) { $colMap[$i] = $dbCol; break; }
        }
    }

    $emailIdx = array_search('email', $colMap);
    $intIdx   = array_search('interested_in', $colMap);
    $rowNum = 1;

    while (($row = fgetcsv($handle)) !== false) {
        $rowNum++;
        $row = array_pad($row, count($headers), '');
        $email = strtolower(trim($row[$emailIdx] ?? ''));

        $data = [];
        foreach ($colMap as $ci => $dbCol) {
            $val = trim($row[$ci] ?? '');
            if ($val === '' || strtoupper($val) === '#ERROR!') { $data[$dbCol] = null; continue; }

            if (in_array($dbCol, $dateCols, true)) {
                // Excel serial date
                if (is_numeric($val) && (int)$val > 20000 && (int)$val < 60000) {
                    $data[$dbCol] = date('Y-m-d', mktime(0,0,0,1,(int)$val-25568,1970));
                } else {
                    if (preg_match('#^(\d{1,2})[/\-](\d{1,2})[/\-](\d{4})$#', $val, $m))
                        $val = "$m[2]/$m[1]/$m[3]";
                    $ts = strtotime($val);
                    $data[$dbCol] = $ts ? date('Y-m-d', $ts) : null;
                }
            } elseif (in_array($dbCol, $intCols, true)) {
                $data[$dbCol] = is_numeric($val) ? (int)$val : 0;
            } else {
                $data[$dbCol] = $val;
            }
        }
        $data['email'] = $email;

        $interested = strtolower($data['interested_in'] ?? '');
        $existing = $db->fetchOne(
            "SELECT lead_id FROM crm_leads WHERE LOWER(COALESCE(email,''))=? AND LOWER(COALESCE(interested_in,''))=?",
            [$email, $interested]
        );
        if ($existing) { $result['skipped']++; continue; }

        if ($db->insertLead($data)) {
            $result['inserted']++;
            $inserted_id = $db->fetchOne("SELECT LAST_INSERT_ID() as id")['id'] ?? null;
            if ($inserted_id) $result['inserted_ids'][] = (int)$inserted_id;
        } else {
            $result['errors']++;
            $result['messages'][] = "Row $rowNum: " . ($db->getLastError() ?? 'insert failed');
        }
    }
    fclose($handle);
    return $result;
}

// Revenue access toggle (admin only, AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action']) && $_POST['action'] === 'toggle_revenue_access'
    && ($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com') {
    header('Content-Type: application/json');
    $uid = intval($_POST['user_id'] ?? 0);
    if ($uid) {
        $row = $db->fetchOne("SELECT can_see_revenue FROM crm_users WHERE id = ?", [$uid]);
        $newVal = $row ? ($row['can_see_revenue'] ? 0 : 1) : 1;
        $db->execute("UPDATE crm_users SET can_see_revenue = ? WHERE id = ?", [$newVal, $uid]);
        echo json_encode(['status' => 'success', 'can_see_revenue' => $newVal]);
    } else {
        echo json_encode(['status' => 'error']);
    }
    exit;
}

// ── User profile: ensure extra columns exist (runs once per request cheaply due to caching) ──
$profileCols = [
    ['first_name',    'VARCHAR(100) DEFAULT NULL'],
    ['last_name',     'VARCHAR(100) DEFAULT NULL'],
    ['company_name',  'VARCHAR(200) DEFAULT NULL'],
    ['designation',   'VARCHAR(150) DEFAULT NULL'],
    ['manager_name',  'VARCHAR(150) DEFAULT NULL'],
    ['phone',         'VARCHAR(50)  DEFAULT NULL'],
    ['work_location', 'VARCHAR(200) DEFAULT NULL'],
    ['linkedin_url',  'VARCHAR(500) DEFAULT NULL'],
    ['bio',           'TEXT         DEFAULT NULL'],
    ['pronouns',      'VARCHAR(50)  DEFAULT NULL'],
    ['profile_photo', 'VARCHAR(500) DEFAULT NULL'],
];
foreach ($profileCols as [$col, $def]) {
    $db->ensureColumnExists('crm_users', $col, $def);
}

// ── Save user profile ──
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action']) && $_POST['action'] === 'save_user_profile'
    && !empty($_SESSION['email'])) {
    header('Content-Type: application/json');
    $uemail = $_SESSION['email'];
    $allowed = ['first_name','last_name','company_name','designation','manager_name','phone','work_location','linkedin_url','bio','pronouns','profile_photo'];
    $data = [];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $_POST)) $data[$f] = trim($_POST[$f]);
    }
    if (!empty($data)) {
        $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($data)));
        $db->execute("UPDATE crm_users SET $sets WHERE LOWER(email) = LOWER(?)", array_merge(array_values($data), [$uemail]));
    }
    echo json_encode(['status' => 'success']);
    exit;
}

// ── Upload profile photo ──
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action']) && $_POST['action'] === 'upload_profile_photo'
    && !empty($_SESSION['email'])
    && isset($_FILES['photo'])) {
    header('Content-Type: application/json');
    $uemail = $_SESSION['email'];
    $file   = $_FILES['photo'];
    $allowed_types = ['image/jpeg','image/png','image/gif','image/webp'];
    if (!in_array($file['type'], $allowed_types, true)) {
        echo json_encode(['status'=>'error','message'=>'Only JPG, PNG, GIF, WEBP allowed']);
        exit;
    }
    if ($file['size'] > 3 * 1024 * 1024) {
        echo json_encode(['status'=>'error','message'=>'Photo must be under 3 MB']);
        exit;
    }
    $ext  = pathinfo($file['name'], PATHINFO_EXTENSION);
    $name = 'user_' . md5($uemail) . '_' . time() . '.' . strtolower($ext);
    $dest = __DIR__ . '/Images/profile_photos/' . $name;
    if (move_uploaded_file($file['tmp_name'], $dest)) {
        $url = 'Images/profile_photos/' . $name;
        $db->execute("UPDATE crm_users SET profile_photo = ? WHERE LOWER(email) = LOWER(?)", [$url, $uemail]);
        echo json_encode(['status'=>'success','url'=>$url]);
    } else {
        echo json_encode(['status'=>'error','message'=>'Upload failed']);
    }
    exit;
}

// ── Get user profile ──
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action']) && $_POST['action'] === 'get_user_profile'
    && !empty($_SESSION['email'])) {
    header('Content-Type: application/json');
    $uemail = $_SESSION['email'];
    $row    = $db->fetchOne("SELECT first_name, last_name, company_name, designation, manager_name, phone, work_location, linkedin_url, bio, pronouns, profile_photo, email, role FROM crm_users WHERE LOWER(email) = LOWER(?)", [$uemail]);
    echo json_encode(['status'=>'success','profile'=> $row ?: []]);
    exit;
}

// ── Get account settings ──
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action']) && $_POST['action'] === 'get_account_settings'
    && !empty($_SESSION['email'])) {
    header('Content-Type: application/json');
    $uemail = $_SESSION['email'];
    $row    = $db->fetchOne("SELECT email, password_hash, email_signature FROM crm_users WHERE LOWER(email) = LOWER(?)", [$uemail]);
    if ($row) {
        // Only expose plain-text passwords; bcrypt hashes stay masked
        $isBcrypt = isset($row['password_hash']) && str_starts_with($row['password_hash'], '$2');
        echo json_encode([
            'status'    => 'success',
            'email'     => $row['email'],
            'password'  => $isBcrypt ? '' : ($row['password_hash'] ?? ''),
            'signature' => $row['email_signature'] ?? '',
        ]);
    } else {
        echo json_encode(['status' => 'error']);
    }
    exit;
}

// ── Save account settings ──
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action']) && $_POST['action'] === 'save_account_settings'
    && !empty($_SESSION['email'])) {
    header('Content-Type: application/json');
    $uemail  = $_SESSION['email'];
    $newEmail = trim($_POST['email'] ?? '');
    $newPass  = $_POST['new_password'] ?? '';
    $updates  = [];
    $errors   = [];

    // Validate and stage email change
    if (!empty($newEmail) && strtolower($newEmail) !== strtolower($uemail)) {
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Invalid email address.';
        } else {
            $taken = $db->fetchOne("SELECT id FROM crm_users WHERE LOWER(email) = LOWER(?) AND LOWER(email) != LOWER(?)", [$newEmail, $uemail]);
            if ($taken) $errors[] = 'That email is already in use.';
            else $updates['email'] = $newEmail;
        }
    }

    // Stage password change
    if ($newPass !== '') {
        $updates['password_hash'] = password_hash($newPass, PASSWORD_BCRYPT);
    }

    if ($errors) {
        echo json_encode(['status' => 'error', 'message' => implode(' ', $errors)]);
        exit;
    }

    if (!empty($updates)) {
        $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($updates)));
        $db->execute("UPDATE crm_users SET $sets WHERE LOWER(email) = LOWER(?)", array_merge(array_values($updates), [$uemail]));
        // Update session email if changed
        if (isset($updates['email'])) $_SESSION['email'] = $updates['email'];
    }
    echo json_encode(['status' => 'success']);
    exit;
}

// ── Save email signature ──
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action']) && $_POST['action'] === 'save_email_signature'
    && !empty($_SESSION['email'])) {
    header('Content-Type: application/json');
    $sig = trim($_POST['signature'] ?? '');
    $db->execute("UPDATE crm_users SET email_signature = ? WHERE LOWER(email) = LOWER(?)", [$sig ?: null, $_SESSION['email']]);
    echo json_encode(['status' => 'success']);
    exit;
}

// Handle CSV import POST — redirect with result counts in URL (no session needed)
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action']) && $_POST['action'] === 'import_leads_csv'
    && ($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com') {

    $isAjaxImport = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    $ins = 0; $skip = 0; $err = 0; $importMessages = [];
    if (isset($_FILES['leads_csv']) && $_FILES['leads_csv']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = __DIR__ . '/uploads/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $safeName   = 'leads-import-' . time() . '.csv';
        $targetPath = $uploadDir . $safeName;
        if (move_uploaded_file($_FILES['leads_csv']['tmp_name'], $targetPath)) {
            $r = importCSVLeadsInline($db, $targetPath);
            @unlink($targetPath);
            $ins = $r['inserted']; $skip = $r['skipped']; $err = $r['errors'];
            $importMessages = $r['messages'] ?? [];
            if (!empty($r['inserted_ids'])) {
                $_SESSION['undo_last'] = ['type' => 'import', 'ids' => $r['inserted_ids'], 'expires' => time() + 300];
            }
        } else {
            $err = 1;
            $importMessages[] = 'Failed to move uploaded file.';
        }
    } else {
        $err = 1;
        $uploadErrCode = $_FILES['leads_csv']['error'] ?? -1;
        $importMessages[] = 'No file uploaded or upload error (code: ' . $uploadErrCode . ').';
    }
    if ($isAjaxImport) {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'success', 'inserted' => $ins, 'skipped' => $skip, 'errors' => $err, 'messages' => array_slice($importMessages, 0, 20)]);
        exit;
    }
    header('Location: staff-dashboard.php?import_done=1&ins=' . $ins . '&skip=' . $skip . '&err=' . $err);
    exit;
}

// Read import result from URL (only shown when import just ran)
$csvImportResult = null;
if (isset($_GET['import_done'])) {
    $csvImportResult = [
        'inserted' => (int)($_GET['ins'] ?? 0),
        'skipped'  => (int)($_GET['skip'] ?? 0),
        'errors'   => (int)($_GET['err'] ?? 0),
        'messages' => [],
    ];
}

// Undo state for page load (survives post-redirect)
$undoAvailable = false;
$undoType = '';
if (isset($_SESSION['undo_last']) && $_SESSION['undo_last']['expires'] > time()) {
    $undoAvailable = true;
    $undoType = $_SESSION['undo_last']['type'];
}

// ==================== SECURITY LAYER - STRICT ROLE ENFORCEMENT ====================
$user_role = null;
if (isset($_SESSION['user_role'])) {
    $user_role = $_SESSION['user_role'];
} elseif (isset($_SESSION['role'])) {
    $user_role = $_SESSION['role'];
}

if (!isset($_SESSION['user_id']) || $user_role === null) {
    if (isAJAX()) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Authentication required']);
        exit;
    }
    header('Location: index.php');
    exit;
}

if ($user_role !== 'Staff' && $user_role !== 'staff' && $user_role !== 'admin') {
    if (isAJAX()) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Access denied']);
        exit;
    }
    header('Location: index.php');
    exit;
}

$current_user = $_SESSION['username'] ?? 'Staff';
$current_user_id = $_SESSION['user_id'] ?? null;

// Revenue visibility: always true for admin, otherwise check DB flag
$canSeeRevenue = (($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com');
if (!$canSeeRevenue && $current_user_id) {
    $me = $db->fetchOne("SELECT can_see_revenue FROM crm_users WHERE id = ?", [$current_user_id]);
    $canSeeRevenue = !empty($me['can_see_revenue']);
}

// Staff list for admin revenue-access dropdown
$revenueStaffList = [];
if (($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com') {
    $revenueStaffList = $db->fetchAll(
        "SELECT id, email, can_see_revenue FROM crm_users WHERE role = 'Staff' ORDER BY email ASC"
    );
}
// Fetch profile for navbar rendering (done first so welcome greeting uses the DB value)
$_nav_email  = $_SESSION['email'] ?? '';
$nav_profile = $_nav_email
    ? $db->fetchOne("SELECT first_name, last_name, profile_photo FROM crm_users WHERE LOWER(email) = LOWER(?)", [$_nav_email])
    : [];
$nav_display_name = trim(($nav_profile['first_name'] ?? '') . ' ' . ($nav_profile['last_name'] ?? ''));
if (empty($nav_display_name)) $nav_display_name = $current_user;
$nav_photo = $nav_profile['profile_photo'] ?? '';

// Welcome greeting: prefer the first_name stored in the user's profile in the DB
$first_name = trim($nav_profile['first_name'] ?? $_SESSION['first_name'] ?? $current_user);
if (empty($first_name)) {
    $first_name = 'Staff';
}
$first_name = htmlspecialchars(explode(' ', $first_name)[0] ?? 'Staff');

// Build navbar avatar HTML
function buildNavbarAvatarHtml(string $photo, string $cssClass = 'navbar-user-av'): string {
    if (str_starts_with($photo, '__avatar__')) {
        // Just show the emoji — we don't know the gradient server-side, JS will enrich on load
        $avMap = [
            'av1'=>'🧑','av2'=>'👩','av3'=>'🧔','av4'=>'👩‍🦱','av5'=>'🦊','av6'=>'🐼',
            'av7'=>'🤖','av8'=>'🐱','av9'=>'🦁','av10'=>'🦋','av11'=>'🌊','av12'=>'🌸',
            'av13'=>'🚀','av14'=>'🐬','av15'=>'⚡','av16'=>'🌙','av17'=>'🦄','av18'=>'🎭',
        ];
        $avId  = str_replace('__avatar__', '', $photo);
        $emoji = $avMap[$avId] ?? '👤';
        return '<span class="' . $cssClass . '">' . $emoji . '</span>';
    }
    if (!empty($photo)) {
        return '<img class="' . $cssClass . ' ' . $cssClass . '--img" src="' . htmlspecialchars($photo) . '" alt="">';
    }
    return '<span class="' . $cssClass . '">👤</span>';
}

// Google Sheets API configuration
if (!defined('GOOGLE_API_KEY')) {
    define('GOOGLE_API_KEY', 'REMOVED_SEE_ARCHIVE_KEEP');
}
if (!defined('GOOGLE_SHEET_ID')) {
    define('GOOGLE_SHEET_ID', '1bOf7qjs9e6q6A7LR-orX3_X6CFRXUGhUq4Jag9RifjI');
}

// Active tabs for live sheet KPI counts and compact sheet stats
if (!defined('GOOGLE_SHEET_STATS_TABS')) {
    define('GOOGLE_SHEET_STATS_TABS', json_encode([
        'exhibitors',
        'speakers',
        'sponsors',
        'investor_pitch',
        'partners_suppliers'
    ]));
}

function getGoogleApiKey() {
    if (defined('GOOGLE_API_KEY') && !empty(GOOGLE_API_KEY)) {
        return GOOGLE_API_KEY;
    }
    return 'REMOVED_SEE_ARCHIVE_KEEP';
}

function getGoogleSheetId() {
    if (defined('GOOGLE_SHEET_ID') && !empty(GOOGLE_SHEET_ID)) {
        return GOOGLE_SHEET_ID;
    }
    return '1bOf7qjs9e6q6A7LR-orX3_X6CFRXUGhUq4Jag9RifjI';
}

function getSheetSpreadsheetId(string $tabKey) {
    $sheetTabs = json_decode(GOOGLE_SHEET_TABS, true);
    if (isset($sheetTabs[$tabKey]['spreadsheet_id']) && !empty($sheetTabs[$tabKey]['spreadsheet_id'])) {
        return $sheetTabs[$tabKey]['spreadsheet_id'];
    }
    return getGoogleSheetId();
}

if (!defined('GOOGLE_OAUTH_CLIENT_ID')) {
    define('GOOGLE_OAUTH_CLIENT_ID', '908713291848-et362bc0qdh03u2uo92sef1jjvp5e6cb.apps.googleusercontent.com');
}

if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', 'REMOVED_SEE_ARCHIVE_KEEP');
}

if (!defined('GEMINI_MODEL')) {
    define('GEMINI_MODEL', 'gemini-2.5-flash');
}

// Define all sheet tabs with their GIDs and labels
// Format: 'unique_key' => ['gid' => 'SHEET_GID', 'label' => 'Display Name']
if (!defined('GOOGLE_SHEET_TABS')) {
    define('GOOGLE_SHEET_TABS', json_encode([
        'information' => ['gid' => '2122225594', 'label' => '📋 Information'],
        'visitors' => ['gid' => '679290324', 'label' => '👥 Visitors'],
        'past_exhibitors' => ['gid' => '111547763', 'label' => '🏢 Past Exhibitors'],
        'sales_exhibitors' => [
            'spreadsheet_id' => '1bOf7qjs9e6q6A7LR-orX3_X6CFRXUGhUq4Jag9RifjI',
            'gid' => '1888566132',
            'label' => '🏢 Exhibitors'
        ],
        'sales_speakers' => [
            'spreadsheet_id' => '1bOf7qjs9e6q6A7LR-orX3_X6CFRXUGhUq4Jag9RifjI',
            'gid' => '2033528385',
            'label' => '🎤 Speakers'
        ],
        'exhibitors' => [
            'spreadsheet_id' => '1qp9pxkLUrFG3A2iRRZfgsWA6sPiHaBQ5_UjbOv-Tqn0',
            'gid' => '599306551',
            'label' => 'Onboarded Exhibitors'
        ],
        'speakers' => [
            'spreadsheet_id' => '1Omd45Y8coiaTmnRWJPejbUl9uvAXRIYFP6B8-32HXyk',
            'gid' => '115804005',
            'label' => 'Onboarded Speakers'
        ],
        'speaker_execution' => [
            'spreadsheet_id' => '1gz8WfRzn7PT4Se0lLZcfd6SbvW_dC8ga1B0Cft9Bebc',
            'gid' => '116010495',
            'label' => '🎬 Speaker Execution'
        ],
        'speakers_registration' => ['gid' => '1485363003', 'label' => '📝 Speakers Registration Form'],
        'investor_pitch' => ['gid' => '1714922107', 'label' => '💼 Investor Pitch'],
        'sponsors' => ['gid' => '1757949858', 'label' => '🤝 Sponsors'],
        'award_nomination' => ['gid' => '1811704950', 'label' => '🏆 Award Nomination'],
        'partners_suppliers' => ['gid' => '1472103691', 'label' => '🔧 Partner and Suppliers'],
        'email_marketing' => ['gid' => '412062788', 'label' => '📧 Email Marketing'],
        'competitor_exhibitor' => ['gid' => '1258173257', 'label' => '🎯 Competitor Exhibitor']
    ]));
}

// Handle AJAX requests
if (isAJAX() && isset($_POST['action'])) {
    handleAJAXRequest($_POST['action']);
}

function getPostArray(string $key): array {
    if (!isset($_POST[$key])) {
        return [];
    }
    $value = $_POST[$key];
    if (is_array($value)) {
        return array_values(array_filter(array_map('trim', $value), fn($item) => $item !== ''));
    }
    $trimmed = trim((string)$value);
    if ($trimmed === '') {
        return [];
    }
    return [$trimmed];
}

// ==================== GOOGLE SHEETS STATS (AJAX) ====================
function rowMatchesShowFilter(array $rowValues, string $showFilter): bool {
    if ($showFilter === '') {
        return true;
    }

    $normalizedFilter = mb_strtolower(trim($showFilter));
    foreach ($rowValues as $cell) {
        $value = trim(mb_strtolower($cell['formattedValue'] ?? ''));
        if ($value === $normalizedFilter) {
            return true;
        }
    }
    return false;
}

function fetch_sheet_stats_ajax($tabKey) {
    header('Content-Type: application/json');

    $showFilter = trim($_POST['show_filter'] ?? '');
    if ($showFilter === 'All Shows') {
        $showFilter = '';
    }

    $apiKey = getGoogleApiKey();
    if (empty($apiKey)) {
        echo json_encode(['status'=>'error','message'=>'Google API key not configured.']);
        exit;
    }

    $sheetTabs = json_decode(GOOGLE_SHEET_TABS, true);

    if (!isset($sheetTabs[$tabKey])) {
        echo json_encode(['status'=>'error','message'=>'Unknown sheet tab.']);
        exit;
    }

    $gid = $sheetTabs[$tabKey]['gid'] ?? null;
    $spreadsheetId = getSheetSpreadsheetId($tabKey);

    if (empty($gid) || empty($spreadsheetId)) {
        echo json_encode(['status'=>'error','message'=>'Sheet configuration missing.']);
        exit;
    }

    // 1) Get sheet titles and properties to map gid -> title
    $metaUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}?fields=sheets(properties(sheetId,title))&key={$apiKey}";
    $meta = fetch_google_sheet_api($metaUrl);
    if (empty($meta['sheets'])) {
        echo json_encode(['status'=>'error','message'=>'Failed to fetch sheet metadata.']);
        exit;
    }
    $sheetTitle = null;
    foreach ($meta['sheets'] as $s) {
        if (isset($s['properties']['sheetId']) && (string)$s['properties']['sheetId'] === (string)intval($gid)) {
            $sheetTitle = $s['properties']['title'];
            break;
        }
    }

    if (!$sheetTitle) {
        echo json_encode(['status'=>'error','message'=>'Unable to locate sheet title for gid.']);
        exit;
    }

    // 2) Fetch grid data for that sheet including cell background colors
    $range = rawurlencode($sheetTitle);
    $dataUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}?ranges={$range}&includeGridData=true&fields=sheets(data(rowData(values(userEnteredFormat/backgroundColor,formattedValue))))&key={$apiKey}";
    $data = fetch_google_sheet_api($dataUrl);
    if (empty($data['sheets'][0]['data'][0]['rowData'])) {
        echo json_encode(['status'=>'error','message'=>'Failed to fetch sheet grid data.']);
        exit;
    }
    $rowData = $data['sheets'][0]['data'][0]['rowData'] ?? [];

    // Color targets (normalized 0-1 RGB)
    $targets = [
        'yellow' => [1.0, 242/255, 204/255], // #fff2cc
        'light_green' => [217/255, 234/255, 211/255], // #d9ead3
        'dark_green' => [147/255, 196/255, 125/255], // #93c47d
    ];

    $total = 0;
    $counts = ['yellow'=>0,'light_green'=>0,'dark_green'=>0];

    // Skip header row if present: heuristic - first row often contains strings like column names.
    // We'll skip the very first row to avoid counting header.
    for ($i = 1; $i < count($rowData); $i++) {
        $row = $rowData[$i];
        $values = $row['values'] ?? [];
        if (empty($values)) continue;

        if (!rowMatchesShowFilter($values, $showFilter)) {
            continue;
        }

        $first = $values[0] ?? [];
        $formatted = trim($first['formattedValue'] ?? '');
        if ($formatted === '') continue; // ignore blank rows

        $total++;

        $bg = $first['userEnteredFormat']['backgroundColor'] ?? null;
        if ($bg) {
            $r = $bg['red'] ?? 0;
            $g = $bg['green'] ?? 0;
            $b = $bg['blue'] ?? 0;
            // find nearest target
            $best = null; $bestDist = 999;
            foreach ($targets as $name => $rgb) {
                $dr = $r - $rgb[0]; $dg = $g - $rgb[1]; $db = $b - $rgb[2];
                $dist = $dr*$dr + $dg*$dg + $db*$db;
                if ($dist < $bestDist) { $bestDist = $dist; $best = $name; }
            }
            // a loose threshold so only strong matches are counted
            if ($bestDist < 0.25) {
                $counts[$best]++;
            }
        }
    }

    $confirmed = $counts['dark_green'];
    $meetings = $counts['yellow'];
    $happy = $counts['light_green'];

    $progress = $total > 0 ? round(($confirmed / $total) * 100, 1) : 0;

    echo json_encode([
        'status'=>'success',
        'data' => [
            'total' => $total,
            'meetings' => $meetings,
            'happy' => $happy,
            'confirmed' => $confirmed,
            'progress' => $progress
        ]
    ]);
    exit;
}

/**
 * Fetch distinct values from the header column labelled 'show' (case-insensitive)
 * Returns JSON { status: 'success', shows: [ ... ] }
 */
function fetch_sheet_shows_ajax($tabKey) {
    header('Content-Type: application/json');

    $apiKey = getGoogleApiKey();
    if (empty($apiKey)) {
        echo json_encode(['status'=>'error','message'=>'Google API key not configured.']);
        exit;
    }

    $sheetTabs = json_decode(GOOGLE_SHEET_TABS, true);
    if (!isset($sheetTabs[$tabKey])) {
        echo json_encode(['status'=>'error','message'=>'Unknown sheet tab.']);
        exit;
    }

    $gid = $sheetTabs[$tabKey]['gid'] ?? null;
    $spreadsheetId = getSheetSpreadsheetId($tabKey);
    if (empty($gid) || empty($spreadsheetId)) {
        echo json_encode(['status'=>'error','message'=>'Sheet configuration missing.']);
        exit;
    }

    // Fetch the sheet grid data but only need header + a sample of rows
    $metaUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}?fields=sheets(properties(sheetId,title))&key={$apiKey}";
    $meta = fetch_google_sheet_api($metaUrl);
    if (empty($meta['sheets'])) {
        echo json_encode(['status'=>'error','message'=>'Failed to fetch sheet metadata.']);
        exit;
    }

    $sheetTitle = null;
    foreach ($meta['sheets'] as $s) {
        if (isset($s['properties']['sheetId']) && (string)$s['properties']['sheetId'] === (string)intval($gid)) {
            $sheetTitle = $s['properties']['title'];
            break;
        }
    }
    if (!$sheetTitle) {
        echo json_encode(['status'=>'error','message'=>'Unable to locate sheet title for gid.']);
        exit;
    }

    $range = rawurlencode($sheetTitle);
    $dataUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}?ranges={$range}&includeGridData=true&fields=sheets(data(rowData(values/formattedValue)))&key={$apiKey}";
    $data = fetch_google_sheet_api($dataUrl);
    if (empty($data['sheets'][0]['data'][0]['rowData'])) {
        echo json_encode(['status'=>'success','shows'=>[]]);
        exit;
    }

    $rowData = $data['sheets'][0]['data'][0]['rowData'];
    // find header row (row 0) and locate the column index named 'show' (case-insensitive)
    $headerRow = $rowData[0]['values'] ?? [];
    $showColIndex = null;
    foreach ($headerRow as $idx => $cell) {
        $val = trim(mb_strtolower($cell['formattedValue'] ?? ''));
        if ($val === 'show' || $val === 'show header' || strpos($val, 'show') !== false) {
            $showColIndex = $idx;
            break;
        }
    }

    $shows = [];
    if ($showColIndex !== null) {
        // iterate rows and collect distinct values from that column
        for ($r = 1; $r < count($rowData); $r++) {
            $values = $rowData[$r]['values'] ?? [];
            $cell = $values[$showColIndex] ?? null;
            $text = trim($cell['formattedValue'] ?? '');
            if ($text === '') continue;
            $shows[$text] = true;
        }
    }

    $list = array_values(array_keys($shows));
    sort($list, SORT_NATURAL | SORT_FLAG_CASE);

    echo json_encode(['status'=>'success','shows'=>$list]);
    exit;
}

function fetch_google_sheet_api(string $url) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    $response = curl_exec($ch);
    $error = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $status < 200 || $status >= 300) {
        return null;
    }

    return json_decode($response, true);
}

function getSheetTitleByGid(array $sheetMeta, $gid) {
    foreach ($sheetMeta as $sheet) {
        $properties = $sheet['properties'] ?? [];
        if (isset($properties['sheetId']) && (string)$properties['sheetId'] === (string)$gid) {
            return $properties['title'] ?? null;
        }
    }
    return null;
}

function countSheetTabColors($sheetTitle, string $spreadsheetId = null) {
    $apiKey = getGoogleApiKey();
    if (empty($spreadsheetId)) {
        $spreadsheetId = getGoogleSheetId();
    }
    $range = rawurlencode($sheetTitle);
    $url = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}?ranges={$range}&includeGridData=true&fields=sheets(data(rowData(values(userEnteredFormat/backgroundColor,formattedValue))))&key={$apiKey}";
    $data = fetch_google_sheet_api($url);
    if (empty($data['sheets'][0]['data'][0]['rowData'])) {
        return ['total' => 0, 'meetings' => 0, 'happy' => 0, 'confirmed' => 0];
    }

    $targets = [
        'yellow' => [1.0, 242/255, 204/255],
        'light_green' => [217/255, 234/255, 211/255],
        'dark_green' => [147/255, 196/255, 125/255],
    ];

    $counts = ['total' => 0, 'meetings' => 0, 'happy' => 0, 'confirmed' => 0];
    $rowData = $data['sheets'][0]['data'][0]['rowData'];

    for ($rowIndex = 1; $rowIndex < count($rowData); $rowIndex++) {
        $row = $rowData[$rowIndex];
        $values = $row['values'] ?? [];
        if (empty($values)) {
            continue;
        }
        $first = $values[0] ?? [];
        $formatted = trim($first['formattedValue'] ?? '');
        if ($formatted === '') {
            continue;
        }

        $counts['total']++;
        $bg = $first['userEnteredFormat']['backgroundColor'] ?? null;
        if (!$bg) {
            continue;
        }

        $r = $bg['red'] ?? 0;
        $g = $bg['green'] ?? 0;
        $b = $bg['blue'] ?? 0;
        $best = null;
        $bestDist = 999;
        foreach ($targets as $name => $rgb) {
            $dr = $r - $rgb[0];
            $dg = $g - $rgb[1];
            $db = $b - $rgb[2];
            $dist = $dr * $dr + $dg * $dg + $db * $db;
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $best = $name;
            }
        }

        if ($bestDist < 0.25) {
            if ($best === 'yellow') {
                $counts['meetings']++;
            } elseif ($best === 'light_green') {
                $counts['happy']++;
            } elseif ($best === 'dark_green') {
                $counts['confirmed']++;
            }
        }
    }

    return $counts;
}

function calculateLiveSheetCounts() {
    $sheetTabs = json_decode(GOOGLE_SHEET_TABS, true);
    $activeTabs = json_decode(GOOGLE_SHEET_STATS_TABS, true);
    $apiKey = getGoogleApiKey();

    $counts = ['total' => 0, 'meetings' => 0, 'happy' => 0, 'confirmed' => 0];
    foreach ($activeTabs as $tabKey) {
        if (empty($sheetTabs[$tabKey])) {
            continue;
        }
        $gid = $sheetTabs[$tabKey]['gid'];
        $spreadsheetId = getSheetSpreadsheetId($tabKey);
        $metaUrl = "https://sheets.googleapis.com/v4/spreadsheets/" . $spreadsheetId . "?fields=sheets(properties(sheetId,title))&key=" . $apiKey;
        $meta = fetch_google_sheet_api($metaUrl);
        if (empty($meta['sheets'])) {
            continue;
        }
        $sheetTitle = getSheetTitleByGid($meta['sheets'], $gid);
        if (!$sheetTitle) {
            continue;
        }
        $tabCounts = countSheetTabColors($sheetTitle, $spreadsheetId);
        $counts['total'] += $tabCounts['total'];
        $counts['meetings'] += $tabCounts['meetings'];
        $counts['happy'] += $tabCounts['happy'];
        $counts['confirmed'] += $tabCounts['confirmed'];
    }

    return $counts;
}

/**
 * Get the embedded iframe URL for a Google Sheet tab
 */
function getSheetIframeUrl($sheetId, $gid = '0') {
    return "https://docs.google.com/spreadsheets/d/{$sheetId}/edit?usp=sharing#gid={$gid}";
}

// Get pagination
$current_page = intval($_GET['page'] ?? 1);
if ($current_page < 1) $current_page = 1;

// Fetch leads and stats
$leads = fetchLeadsWithAdvancedSorting($current_page);
$total_stats = calculateStatistics();

// ==================== GET DASHBOARD STATISTICS ====================
function calculateStatistics() {
    global $db;
    $all_leads = $db->fetchAll("
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN meeting_booked = 1 THEN 1 ELSE 0 END) as meeting_booked,
            SUM(CASE WHEN comments LIKE '%Happy to Proceed%' OR comments LIKE '%Quotation Sent%' THEN 1 ELSE 0 END) as happy_to_proceed,
            SUM(CASE WHEN comments LIKE '%Confirmed%' OR comments LIKE '%Deal Confirmed%' THEN 1 ELSE 0 END) as confirmed
        FROM crm_leads
    ");
    return $all_leads[0] ?? [
        'total' => 0,
        'meeting_booked' => 0,
        'happy_to_proceed' => 0,
        'confirmed' => 0
    ];
}

function getShowNames() {
    global $db;
    $rows = $db->fetchAll("SELECT DISTINCT COALESCE(NULLIF(show_name, ''), 'Unassigned') AS show_name FROM crm_leads ORDER BY show_name ASC");
    return array_filter(array_map(function ($row) {
        return trim($row['show_name'] ?? '');
    }, $rows));
}

function getLeadFunnelCounts() {
    global $db;
    $rows = $db->fetchAll("SELECT 
        SUM(CASE WHEN LOWER(comments) LIKE '%confirmed%' OR LOWER(comments) LIKE '%deal confirmed%' THEN 1 ELSE 0 END) as won,
        SUM(CASE WHEN LOWER(comments) LIKE '%happy to proceed%' OR LOWER(comments) LIKE '%quotation sent%' THEN 1 ELSE 0 END) as contacted,
        SUM(CASE WHEN meeting_booked = 1 THEN 1 ELSE 0 END) as meeting_booked,
        SUM(CASE WHEN LOWER(comments) NOT LIKE '%confirmed%' AND LOWER(comments) NOT LIKE '%happy to proceed%' AND meeting_booked = 0 THEN 1 ELSE 0 END) as new
        FROM crm_leads");
    return $rows[0] ?? ['won'=>0,'contacted'=>0,'meeting_booked'=>0,'new'=>0];
}

function getRecentActivity() {
    global $db;
    $rows = $db->fetchAll("SELECT lead_id, lead_name, email, updated_at, created_at FROM crm_leads ORDER BY COALESCE(updated_at, created_at, lead_id) DESC LIMIT 5");
    return $rows ?: [];
}

function getShowSortMap() {
    $showMeta = getShowMetadataMap();
    $showSort = [];
    foreach (getOrderedShowKeys() as $index => $showKey) {
        $meta = $showMeta[$showKey] ?? [];
        $showSort[$showKey] = [
            'position' => $index + 1,
            'end_date' => $meta['end_date'] ?? null,
        ];
    }
    return $showSort;
}

function buildShowSortExpression() {
    $showSortMap = getShowSortMap();
    $normalizedShowSql = "LOWER(TRIM(COALESCE(NULLIF(show_name, ''), '')))";
    // sentinel values:
    $endedSentinel = 999999; // ensures ended shows sort after all others
    $unknownSentinel = 99999; // fallback for unknown shows
    $cases = [];
    foreach ($showSortMap as $showKey => $meta) {
        $position = intval($meta['position']);
        $likeKey = "%{$showKey}%";
        if (!empty($meta['end_date'])) {
            $endDate = $meta['end_date'];
            $cases[] = "WHEN {$normalizedShowSql} LIKE '{$likeKey}' AND CURRENT_DATE() > '{$endDate}' THEN {$endedSentinel}";
        }
        $cases[] = "WHEN {$normalizedShowSql} LIKE '{$likeKey}' THEN {$position}";
    }
    $cases[] = "ELSE {$unknownSentinel}";
    return "CASE\n        " . implode("\n        ", $cases) . "\n    END";
}

function fetchLeadsWithAdvancedSorting($page = 1) {
    global $db;
    $limit = PAGINATION_LIMIT;
    $offset = ($page - 1) * $limit;
    $showSortExpr = buildShowSortExpression();
    $query = "
        SELECT *,
            {$showSortExpr} AS show_sort,
            CASE
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('fresh', 'new') THEN 1
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('followup initiated', 'followup', 'follow-up initiated') THEN 2
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('quotation sent', 'quotation', 'quoted') THEN 3
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('discussion in progress', 'discussion', 'contact initiated', 'contacted') THEN 4
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('deal confirmed', 'confirmed') THEN 5
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('not interested', 'not interested') THEN 6
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('duplicate entry', 'duplicate') THEN 7
                ELSE 8
            END AS status_sort
        FROM crm_leads
        ORDER BY
            show_sort ASC,
            COALESCE(next_followup, '9999-12-31') ASC,
            status_sort ASC,
            COALESCE(created_at, lead_date, lead_id) DESC
        LIMIT ? OFFSET ?
    ";
    return $db->fetchAll($query, [$limit, $offset]);
}

// ==================== HANDLE AJAX REQUESTS ====================
function handleAJAXRequest($action) {
    global $db;
    header('Content-Type: application/json');

    // New dashboard AJAX endpoints
    if ($action === 'fetch_metrics') {
        $role = trim($_POST['role'] ?? 'all');
        $show = trim($_POST['show'] ?? '');
        $assignedTos = getPostArray('assigned_to');
        $leadSources = getPostArray('lead_source');
        $statuses = getPostArray('status');
        $paymentMethods = getPostArray('payment_method');
        $metrics = getDashboardMetrics($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
        echo json_encode(['status' => 'success', 'data' => $metrics]);
        exit;
    }

    if ($action === 'fetch_funnel') {
        $role = trim($_POST['role'] ?? 'all');
        $show = trim($_POST['show'] ?? '');
        $assignedTos = getPostArray('assigned_to');
        $leadSources = getPostArray('lead_source');
        $statuses = getPostArray('status');
        $paymentMethods = getPostArray('payment_method');
        $funnel = getLeadFunnelByRole($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
        echo json_encode(['status' => 'success', 'data' => $funnel]);
        exit;
    }

    if ($action === 'fetch_sources') {
        $role = trim($_POST['role'] ?? 'all');
        $show = trim($_POST['show'] ?? '');
        $assignedTos = getPostArray('assigned_to');
        $leadSources = getPostArray('lead_source');
        $statuses = getPostArray('status');
        $paymentMethods = getPostArray('payment_method');
        $sources = getLeadSourcesByRole($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
        echo json_encode(['status' => 'success', 'data' => $sources]);
        exit;
    }

    if ($action === 'fetch_revenue_sources') {
        $role = trim($_POST['role'] ?? 'all');
        $show = trim($_POST['show'] ?? '');
        $assignedTos = getPostArray('assigned_to');
        $leadSources = getPostArray('lead_source');
        $statuses = getPostArray('status');
        $paymentMethods = getPostArray('payment_method');
        $revenueSources = getRevenueBySource($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods, 'payment_method');
        echo json_encode(['status' => 'success', 'data' => $revenueSources]);
        exit;
    }

    if ($action === 'fetch_status_distribution') {
        $role = trim($_POST['role'] ?? 'all');
        $show = trim($_POST['show'] ?? '');
        $assignedTos = getPostArray('assigned_to');
        $leadSources = getPostArray('lead_source');
        $statuses = getPostArray('status');
        $paymentMethods = getPostArray('payment_method');
        $statusDistribution = getStatusDistributionByRole($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
        echo json_encode(['status' => 'success', 'data' => $statusDistribution]);
        exit;
    }

    if ($action === 'fetch_activity_bottleneck') {
        $role = trim($_POST['role'] ?? 'all');
        $show = trim($_POST['show'] ?? '');
        $assignedTos = getPostArray('assigned_to');
        $leadSources = getPostArray('lead_source');
        $statuses = getPostArray('status');
        $paymentMethods = getPostArray('payment_method');
        $bottleneck = getActivityBottleneckByRole($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
        echo json_encode(['status' => 'success', 'data' => $bottleneck]);
        exit;
    }

    if ($action === 'fetch_activity_outcome') {
        $role = trim($_POST['role'] ?? 'all');
        $show = trim($_POST['show'] ?? '');
        $assignedTos = getPostArray('assigned_to');
        $leadSources = getPostArray('lead_source');
        $statuses = getPostArray('status');
        $paymentMethods = getPostArray('payment_method');
        $activityOutcome = getActivityOutcomeByRole($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
        echo json_encode(['status' => 'success', 'data' => $activityOutcome]);
        exit;
    }

    if ($action === 'fetch_show_metrics') {
        $role = trim($_POST['role'] ?? 'all');
        $showMetrics = getShowMetricsForRole($role);
        echo json_encode(['status' => 'success', 'data' => $showMetrics]);
        exit;
    }

    if ($action === 'fetch_leads_filtered') {
        $role = trim($_POST['role'] ?? 'all');
        $search = trim($_POST['search'] ?? '');
        $statusArray = getPostArray('status');
        $status = $statusArray[0] ?? '';
        $page = intval($_POST['page'] ?? 1);
        $show = trim($_POST['show'] ?? '');
        $followupStart = trim($_POST['followup_start'] ?? '');
        $followupEnd = trim($_POST['followup_end'] ?? '');
        $perPage = intval($_POST['per_page'] ?? 5);
        if (!in_array($perPage, [5, 10, 25, 100], true)) $perPage = 5;

        $leads = getDashboardLeadsFiltered($role, $search, $status, $page, $show, [], [], [], [], $followupStart, $followupEnd, $perPage);
        $totalCount = getDashboardLeadsCount($role, $search, $status, $show, [], [], [], [], $followupStart, $followupEnd);
        $totalPages = max(1, (int)ceil($totalCount / $perPage));

        echo json_encode([
            'status' => 'success',
            'leads' => $leads,
            'total_count' => $totalCount,
            'total_pages' => $totalPages,
            'per_page' => $perPage,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        exit;
    }

    if ($action === 'bulk_delete_leads' && ($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com') {
        $ids = json_decode($_POST['lead_ids'] ?? '[]', true);
        if (!is_array($ids) || empty($ids)) {
            echo json_encode(['status' => 'error', 'message' => 'No leads selected']);
            exit;
        }
        $ids = array_map('intval', $ids);
        $ids = array_filter($ids, fn($id) => $id > 0);
        if (empty($ids)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid lead IDs']);
            exit;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        // Save rows for undo before deleting
        $rows = $db->fetchAll("SELECT * FROM crm_leads WHERE lead_id IN ($placeholders)", array_values($ids));
        $stmt = $db->execute("DELETE FROM crm_leads WHERE lead_id IN ($placeholders)", array_values($ids));
        if ($stmt) {
            if (!empty($rows)) {
                $_SESSION['undo_last'] = ['type' => 'delete', 'rows' => $rows, 'expires' => time() + 300];
            }
            echo json_encode(['status' => 'success', 'deleted' => count($ids), 'undo' => true]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Delete failed']);
        }
        exit;
    }

    if ($action === 'undo_last_action' && ($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com') {
        $undo = $_SESSION['undo_last'] ?? null;
        if (!$undo || ($undo['expires'] < time())) {
            echo json_encode(['status' => 'error', 'message' => 'Nothing to undo or session expired']);
            exit;
        }
        unset($_SESSION['undo_last']);

        if ($undo['type'] === 'delete') {
            $restored = 0;
            foreach ($undo['rows'] as $row) {
                $cols = array_keys($row);
                $ph = implode(',', array_fill(0, count($cols), '?'));
                $colList = implode(',', array_map(fn($c) => "`$c`", $cols));
                try {
                    $db->execute("INSERT INTO crm_leads ($colList) VALUES ($ph)", array_values($row));
                    $restored++;
                } catch (\Exception $e) { /* skip duplicates */ }
            }
            echo json_encode(['status' => 'success', 'restored' => $restored]);
        } elseif ($undo['type'] === 'import') {
            $ids = array_map('intval', $undo['ids']);
            $ids = array_filter($ids, fn($id) => $id > 0);
            if ($ids) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $db->execute("DELETE FROM crm_leads WHERE lead_id IN ($ph)", array_values($ids));
            }
            echo json_encode(['status' => 'success', 'removed' => count($ids)]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Unknown undo type']);
        }
        exit;
    }

    if ($action === 'save_lead_field') {
        $email = trim($_POST['email'] ?? '');
        $field = trim($_POST['field'] ?? '');
        $value = trim($_POST['value'] ?? '');

        $allowedFields = [
            'name', 'company_name', 'company_website', 'email', 'mobile', 'interested_in', 'lead_source', 'lead_date',
            'assigned_to', 'status_color', 'designation', 'meeting_booked', 'personal_linkedin',
            'pitch_deck_url', 'company_linkedin', 'reply_status', 'next_followup', 'comments',
            'stand_size', 'amount', 'payment_status', 'payment_method', 'time_allocated', 'pitch_guideline',
            'welcome_email', 'welcome_msg', 'show_name', 'linkedin_headline', 'email_count', 'call_count', 'whatsapp_count'
        ];

        if (!in_array($field, $allowedFields, true)) {
            echo json_encode(['status' => 'error', 'message' => 'Field update not permitted.']);
            exit;
        }

        $lead = $db->getLeadByEmail($email);
        if (!$lead) {
            echo json_encode(['status' => 'error', 'message' => 'Lead not found.']);
            exit;
        }

        // ── Special handling for assigned_to changes ──────────────────────────
        if ($field === 'assigned_to' && $value !== ($lead['assigned_to'] ?? '')) {
            $currentAssignee  = $lead['assigned_to'] ?? 'Unassigned';
            $requesterEmail   = $_SESSION['email'] ?? '';
            $isAdmin          = ($_SESSION['role'] ?? '') === 'admin' || $requesterEmail === 'admin@b2bgrowthexpo.com';

            // Get requester display name
            $requesterRow  = $db->fetchOne(
                "SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS display_name
                 FROM crm_users WHERE email = ? LIMIT 1", [$requesterEmail]
            );
            $requesterName = trim($requesterRow['display_name'] ?? '') ?: $requesterEmail;
            $leadName      = trim($lead['lead_name'] ?? '') ?: $lead['email'];

            $hasCurrentOwner = !empty($currentAssignee) && $currentAssignee !== 'Unassigned';

            if ($hasCurrentOwner) {
                // Look up current owner's email
                $ownerRow   = $db->fetchOne(
                    "SELECT email FROM crm_users
                     WHERE TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) = ? LIMIT 1",
                    [$currentAssignee]
                );
                $ownerEmail = $ownerRow['email'] ?? null;

                $requesterIsOwner = $ownerEmail && $ownerEmail === $requesterEmail;
                // True when the new target is the requester themselves (self-assign / "taking")
                $isSelfAssign = (strcasecmp($value, $requesterName) === 0);

                // ── Admin: bypass all approval logic ─────────────────────────────
                if ($isAdmin) {
                    $db->updateLeadByEmail($email, ['assigned_to' => $value]);

                    // Notify the displaced owner (if there was one and it isn't the admin themselves)
                    if ($ownerEmail && !$requesterIsOwner) {
                        $db->execute(
                            "INSERT INTO crm_notifications (for_user_email, type, title, body, data) VALUES (?,?,?,?,?)",
                            [
                                $ownerEmail, 'reassignment_admin',
                                'A lead was reassigned by admin',
                                "Admin reassigned your lead \"{$leadName}\" to {$value}.",
                                json_encode(['lead_email' => $email, 'lead_name' => $leadName, 'new_assignee' => $value])
                            ]
                        );
                        $ownerMailRow = $db->fetchOne("SELECT mail_settings FROM crm_users WHERE email = ? LIMIT 1", [$ownerEmail]);
                        $ownerCreds   = smtp_creds_from_mail_settings($ownerMailRow['mail_settings'] ?? null, $currentAssignee);
                        if ($ownerCreds) {
                            messenger_send_email($ownerEmail,
                                "Hi {$currentAssignee},\n\nAdmin has reassigned your lead \"{$leadName}\" to {$value}.\n\nB2B Growth Expo CRM",
                                $ownerCreds
                            );
                        }
                    }

                    // Notify the new assignee that a lead has been assigned to them
                    $newAssigneeRow = $db->fetchOne(
                        "SELECT email, mail_settings,
                                TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS display_name
                         FROM crm_users
                         WHERE TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) = ? LIMIT 1",
                        [$value]
                    );
                    if (!empty($newAssigneeRow['email']) && $newAssigneeRow['email'] !== $requesterEmail) {
                        $newAssigneeEmail = $newAssigneeRow['email'];
                        $db->execute(
                            "INSERT INTO crm_notifications (for_user_email, type, title, body, data) VALUES (?,?,?,?,?)",
                            [
                                $newAssigneeEmail, 'reassignment_approved',
                                'A lead has been assigned to you',
                                "Admin has assigned the lead \"{$leadName}\" to you.",
                                json_encode(['lead_email' => $email, 'lead_name' => $leadName])
                            ]
                        );
                        $newCreds = smtp_creds_from_mail_settings($newAssigneeRow['mail_settings'] ?? null, $newAssigneeRow['display_name'] ?? $value);
                        if ($newCreds) {
                            messenger_send_email($newAssigneeEmail,
                                "Hi {$value},\n\nAdmin has assigned the lead \"{$leadName}\" to you in the CRM.\n\nB2B Growth Expo CRM",
                                $newCreds
                            );
                        }
                    }

                    echo json_encode(['status' => 'success']);
                    exit;
                }

                // ── Owner assigning to themselves (no-op) ─────────────────────
                if ($requesterIsOwner && $isSelfAssign) {
                    echo json_encode(['status' => 'success']);
                    exit;
                }

                // ── Scenario A — "Taking": non-owner self-assigning ───────────
                // Another staff member wants to take a lead that belongs to someone else.
                // The current owner must approve.
                if ($isSelfAssign && !$requesterIsOwner) {
                    $existing = $db->fetchOne(
                        "SELECT request_id FROM crm_reassignment_requests
                         WHERE lead_email = ? AND to_user_email = ? AND status = 'pending' LIMIT 1",
                        [$email, $requesterEmail]
                    );
                    if ($existing) {
                        echo json_encode(['status' => 'pending', 'message' => 'You already have a pending request for this lead. The owner has been notified.']);
                        exit;
                    }

                    $db->execute(
                        "INSERT INTO crm_reassignment_requests
                             (lead_email, from_user_email, to_user_email, to_user_name, initiated_by_email)
                         VALUES (?,?,?,?,?)",
                        [$email, $ownerEmail ?? $currentAssignee, $requesterEmail, $requesterName, $requesterEmail]
                    );
                    $requestId = $db->fetchOne("SELECT LAST_INSERT_ID() AS id")['id'] ?? 0;

                    if ($ownerEmail) {
                        $db->execute(
                            "INSERT INTO crm_notifications (for_user_email, type, title, body, data) VALUES (?,?,?,?,?)",
                            [
                                $ownerEmail, 'reassignment_request',
                                "{$requesterName} wants to take your lead",
                                "{$requesterName} has requested to take over your lead \"{$leadName}\". Please approve or deny.",
                                json_encode(['request_id' => $requestId, 'lead_email' => $email, 'lead_name' => $leadName, 'type' => 'taking'])
                            ]
                        );
                        $ownerMailRow = $db->fetchOne(
                            "SELECT mail_settings, TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS display_name
                             FROM crm_users WHERE email = ? LIMIT 1", [$ownerEmail]
                        );
                        $ownerCreds = smtp_creds_from_mail_settings($ownerMailRow['mail_settings'] ?? null, $ownerMailRow['display_name'] ?? $currentAssignee);
                        if ($ownerCreds) {
                            messenger_send_email($ownerEmail,
                                "Hi {$currentAssignee},\n\n{$requesterName} has requested to take over your lead \"{$leadName}\".\n\nPlease log in to the CRM to approve or deny this request.\n\nB2B Growth Expo CRM",
                                $ownerCreds
                            );
                        }
                    }

                    echo json_encode([
                        'status'  => 'pending',
                        'message' => "Request sent to {$currentAssignee} for approval.",
                    ]);
                    exit;
                }

                // ── Scenario B — "Giving": owner assigning to someone else ────
                // The current owner is handing their lead to a team member.
                // The new assignee must accept.
                if ($requesterIsOwner && !$isSelfAssign) {
                    // Look up the target user's email
                    $targetRow = $db->fetchOne(
                        "SELECT email, mail_settings,
                                TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS display_name
                         FROM crm_users
                         WHERE TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) = ? LIMIT 1",
                        [$value]
                    );
                    if (!$targetRow) {
                        echo json_encode(['status' => 'error', 'message' => "Could not find user \"{$value}\" in the system."]);
                        exit;
                    }
                    $targetEmail = $targetRow['email'];

                    $existing = $db->fetchOne(
                        "SELECT request_id FROM crm_reassignment_requests
                         WHERE lead_email = ? AND to_user_email = ? AND status = 'pending' LIMIT 1",
                        [$email, $targetEmail]
                    );
                    if ($existing) {
                        echo json_encode(['status' => 'pending', 'message' => "{$value} already has a pending assignment request for this lead."]);
                        exit;
                    }

                    $db->execute(
                        "INSERT INTO crm_reassignment_requests
                             (lead_email, from_user_email, to_user_email, to_user_name, initiated_by_email)
                         VALUES (?,?,?,?,?)",
                        [$email, $requesterEmail, $targetEmail, $value, $requesterEmail]
                    );
                    $requestId = $db->fetchOne("SELECT LAST_INSERT_ID() AS id")['id'] ?? 0;

                    $db->execute(
                        "INSERT INTO crm_notifications (for_user_email, type, title, body, data) VALUES (?,?,?,?,?)",
                        [
                            $targetEmail, 'reassignment_request',
                            "{$requesterName} wants to assign you a lead",
                            "{$requesterName} would like to assign the lead \"{$leadName}\" to you. Please accept or decline.",
                            json_encode(['request_id' => $requestId, 'lead_email' => $email, 'lead_name' => $leadName, 'type' => 'giving'])
                        ]
                    );
                    $targetCreds = smtp_creds_from_mail_settings($targetRow['mail_settings'] ?? null, $targetRow['display_name'] ?? $value);
                    if ($targetCreds) {
                        messenger_send_email($targetEmail,
                            "Hi {$value},\n\n{$requesterName} would like to assign the lead \"{$leadName}\" to you.\n\nPlease log in to the CRM to accept or decline.\n\nB2B Growth Expo CRM",
                            $targetCreds
                        );
                    }

                    echo json_encode([
                        'status'  => 'pending',
                        'message' => "Request sent to {$value}. They need to accept before the lead transfers.",
                    ]);
                    exit;
                }

                // ── Non-owner trying to reassign to a third party ─────────────
                echo json_encode(['status' => 'error', 'message' => 'You can only request to take a lead for yourself, not assign it to others.']);
                exit;
            }
            // Lead is Unassigned — fall through to direct save below
        }
        // ── End assigned_to special handling ──────────────────────────────

        $updateData = [];
        if ($field === 'name') {
            $updateData['lead_name'] = $value;
        } elseif ($field === 'meeting_booked') {
            $updateData['meeting_booked'] = in_array(strtolower($value), ['1', 'yes', 'true', '✓'], true) ? 1 : 0;
        } else {
            $updateData[$field] = $value;
        }

        $rowsUpdated = $db->updateLeadByEmail($email, $updateData);
        if ($rowsUpdated === false) {
            echo json_encode(['status' => 'error', 'message' => 'Update failed.']);
            exit;
        }

        $response = ['status' => 'success'];
        if ($field === 'email' && !empty($updateData['email'])) {
            $response['updated_email'] = $updateData['email'];
        }

        echo json_encode($response);
        exit;
    }

    // Create a new lead when email is provided for a new row
    if ($action === 'create_lead') {
        $email = trim($_POST['email'] ?? '');
        $name = trim($_POST['name'] ?? '');
        $interestedIn = trim($_POST['interested_in'] ?? '');

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid email provided']);
            exit;
        }

        $existing = $db->fetchOne(
            "SELECT lead_id FROM crm_leads WHERE LOWER(COALESCE(email,'')) = ? AND LOWER(COALESCE(interested_in,'')) = ?",
            [strtolower($email), strtolower($interestedIn)]
        );
        if ($existing) {
            echo json_encode(['status' => 'error', 'message' => 'A lead with this email and interest already exists']);
            exit;
        }

        $leadDate = trim($_POST['lead_date'] ?? '');

        $insertData = [
            'email' => $email,
            'reply_status' => 'fresh'
        ];

        if (!empty($leadDate)) {
            $insertData['lead_date'] = $leadDate;
        }

        if (!empty($interestedIn)) {
            $insertData['interested_in'] = $interestedIn;
        }

        if (!empty($name)) {
            $insertData['lead_name'] = $name;
        }

        $newId = $db->insertLead($insertData);
        if ($newId === false) {
            $dberr = method_exists($db, 'getLastError') ? $db->getLastError() : null;
            echo json_encode(['status' => 'error', 'message' => 'Failed to create lead', 'error' => $dberr]);
            exit;
        }

        $created = $db->getLeadByEmail($email);
        echo json_encode(['status' => 'success', 'lead' => $created]);
        exit;
    }

    // Custom action to fetch sheet stats based on cell background colors
    if ($action === 'fetch_sheet_stats') {
        $tab = $_POST['tab'] ?? '';
        fetch_sheet_stats_ajax($tab);
    }

    // Fetch distinct show values for a given sheet tab
    if ($action === 'fetch_sheet_shows') {
        $tab = $_POST['tab'] ?? '';
        fetch_sheet_shows_ajax($tab);
    }

    if ($action === 'ai_search') {
        $query = trim($_POST['query'] ?? '');
        $role = trim($_POST['role'] ?? 'all');
        $show = trim($_POST['show'] ?? '');

        if ($query === '') {
            echo json_encode(['status' => 'error', 'message' => 'Please enter a question or prompt.']);
            exit;
        }

        $metrics = getDashboardMetrics($role, $show);
        $funnel = getLeadFunnelByRole($role, $show);
        $sources = getLeadSourcesByRole($role, $show);
        $leadMatches = fetchAiLeadMatches($role, $query, $show);
        $sheetSummary = getGoogleSheetsContext();

        $prompt = buildAiSearchPrompt($query, $role, $show, $metrics, $funnel, $sources, $leadMatches, $sheetSummary);
        $gemini = callGeminiApi($prompt);

        if ($gemini['status'] !== 'success') {
            echo json_encode(['status' => 'error', 'message' => $gemini['message'] ?? 'Unable to reach Gemini API.']);
            exit;
        }
        
        echo json_encode(['status' => 'success', 'response' => $gemini['output']]);
        exit;
    }

    if ($action === 'search_leads') {
        $q = trim($_POST['q'] ?? '');
        if ($q === '') {
            echo json_encode(['status'=>'success','results'=>[]]);
            exit;
        }
        $like = '%' . $q . '%';
        $rows = $db->fetchAll("SELECT lead_id, lead_name, email, company_name FROM crm_leads WHERE lead_name LIKE ? OR email LIKE ? OR company_name LIKE ? LIMIT 50", [$like,$like,$like]);
        echo json_encode(['status'=>'success','results'=>$rows]);
        exit;
    }

    // ── Messenger: list leads with last-message preview ──────────────────────
    if ($action === 'fetch_messenger_leads') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $isAdmin = ($_SESSION['role'] ?? '') === 'admin' || $sessionEmail === 'admin@b2bgrowthexpo.com';
        $q = trim($_POST['q'] ?? '');

        $whereConditions = [];
        $params = [];

        if (!$isAdmin) {
            $userRow = $db->fetchOne(
                "SELECT TRIM(CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,''))) AS display_name
                 FROM crm_users WHERE email = ? LIMIT 1",
                [$sessionEmail]
            );
            $displayName = trim($userRow['display_name'] ?? '');
            if (!empty($displayName)) {
                $whereConditions[] = 'l.assigned_to = ?';
                $params[] = $displayName;
            }
            $whereConditions[] = "(l.assigned_to IS NOT NULL AND l.assigned_to != 'Unassigned')";
        }

        if ($q !== '') {
            $like = '%' . $q . '%';
            $whereConditions[] = '(l.lead_name LIKE ? OR l.email LIKE ? OR l.company_name LIKE ? OR l.mobile LIKE ?)';
            $params[] = $like; $params[] = $like; $params[] = $like; $params[] = $like;
        }

        $whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';

        // Window function for last message per lead — avoids N+1 correlated subquery
        $sql = "SELECT l.lead_id, l.lead_name, l.company_name, l.email, l.mobile,
                       lm.body AS last_body, lm.direction AS last_direction, lm.created_at AS last_at,
                       COALESCE(uc.unread_count, 0) AS unread_count
                FROM crm_leads l
                LEFT JOIN (
                    SELECT lead_email, body, direction, created_at,
                           ROW_NUMBER() OVER (PARTITION BY lead_email ORDER BY message_id DESC) AS rn
                    FROM crm_messages
                ) lm ON lm.lead_email = l.email AND lm.rn = 1
                LEFT JOIN (
                    SELECT lead_email, COUNT(*) AS unread_count
                    FROM crm_messages
                    WHERE direction = 'received' AND is_read = 0 AND channel != 'note'
                      AND LOWER(for_user_email) = LOWER(?)
                    GROUP BY lead_email
                ) uc ON uc.lead_email = l.email
                {$whereClause}
                ORDER BY lm.created_at DESC, COALESCE(l.lead_date, l.created_at) DESC";

        // sessionEmail scopes unread counts to this user's inbox (added just before fetchAll)
        $leadsParams = array_merge([$sessionEmail], $params);
        $leads = $db->fetchAll($sql, $leadsParams);
        foreach ($leads as &$lead) {
            $raw = $lead['last_body'] ?? '';
            $raw = preg_replace('/<(style|script|head)[^>]*>.*?<\/\1>/si', '', $raw);
            $raw = strip_tags(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $lead['last_body'] = mb_substr(trim(preg_replace('/\s+/', ' ', $raw)), 0, 60);
        }
        unset($lead);
        echo json_encode(['status' => 'success', 'leads' => $leads]);
        exit;
    }

    // ── Notifications: fetch unread count + recent list ───────────────────
    if ($action === 'fetch_notifications') {
        $sessionEmail = $_SESSION['email'] ?? '';
        // Bell is only for reassignment-related notifications
        $reassignTypes = "('reassignment_request','reassignment_approved','reassignment_denied','reassignment_admin')";
        $notifications = $db->fetchAll(
            "SELECT notification_id, type, title, body, data, is_read, created_at
             FROM crm_notifications WHERE for_user_email = ?
             AND type IN {$reassignTypes}
             ORDER BY created_at DESC LIMIT 30",
            [$sessionEmail]
        );
        $unreadCount = $db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM crm_notifications
             WHERE for_user_email = ? AND is_read = 0 AND type IN {$reassignTypes}",
            [$sessionEmail]
        )['cnt'] ?? 0;
        // Also attach pending reassignment requests where this user is the owner
        $pendingRequests = $db->fetchAll(
            "SELECT r.request_id, r.lead_email, r.to_user_name, r.requested_at,
                    COALESCE(l.lead_name, '') AS lead_name,
                    l.company_name
             FROM crm_reassignment_requests r
             LEFT JOIN crm_leads l ON l.email = r.lead_email
             WHERE r.from_user_email = ? AND r.status = 'pending'
             ORDER BY r.requested_at DESC",
            [$sessionEmail]
        );
        echo json_encode([
            'status'          => 'success',
            'unread_count'    => (int)$unreadCount,
            'notifications'   => $notifications,
            'pending_requests'=> $pendingRequests,
        ]);
        exit;
    }

    // ── Notifications: mark one or all as read ────────────────────────────
    if ($action === 'mark_notification_read') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $notifId = (int)($_POST['notification_id'] ?? 0);
        if ($notifId > 0) {
            $db->execute(
                "UPDATE crm_notifications SET is_read = 1 WHERE notification_id = ? AND for_user_email = ?",
                [$notifId, $sessionEmail]
            );
        } else {
            $db->execute(
                "UPDATE crm_notifications SET is_read = 1 WHERE for_user_email = ?",
                [$sessionEmail]
            );
        }
        echo json_encode(['status' => 'success']);
        exit;
    }

    // ── Notifications: clear read or all ─────────────────────────────────
    if ($action === 'clear_notifications') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $which = $_POST['which'] ?? 'read';
        if ($which === 'all') {
            $db->execute("DELETE FROM crm_notifications WHERE for_user_email = ?", [$sessionEmail]);
        } elseif ($which === 'selected') {
            $rawIds = $_POST['ids'] ?? '[]';
            $ids    = json_decode($rawIds, true);
            if (is_array($ids) && !empty($ids)) {
                $ids = array_values(array_map('intval', array_filter($ids, 'is_numeric')));
                if (!empty($ids)) {
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $db->execute(
                        "DELETE FROM crm_notifications WHERE for_user_email = ? AND notification_id IN ($placeholders)",
                        array_merge([$sessionEmail], $ids)
                    );
                }
            }
        } else {
            $db->execute("DELETE FROM crm_notifications WHERE for_user_email = ? AND is_read = 1", [$sessionEmail]);
        }
        echo json_encode(['status' => 'success']);
        exit;
    }

    // ── FAB: fetch unread incoming message count (scoped by assigned_to) ──
    if ($action === 'fetch_fab_unread') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $row = $db->fetchOne(
            "SELECT COUNT(*) AS cnt
             FROM crm_messages
             WHERE direction='received' AND is_read=0 AND channel != 'note'
               AND folder NOT IN ('bin','draft','sent')
               AND LOWER(for_user_email) = LOWER(?)",
            [$sessionEmail]
        );
        echo json_encode([
            'status' => 'success',
            'total'  => (int)($row['cnt'] ?? 0),
        ]);
        exit;
    }

    // ── FAB: mark all received messages as read for this user's leads ─────
    if ($action === 'mark_messages_read') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $leadEmail    = trim($_POST['lead_email'] ?? '');

        if ($leadEmail !== '') {
            // Mark a specific thread read — only this user's copy
            $db->execute(
                "UPDATE crm_messages SET is_read=1
                 WHERE LOWER(lead_email)=LOWER(?) AND direction='received' AND is_read=0
                   AND LOWER(for_user_email)=LOWER(?)",
                [$leadEmail, $sessionEmail]
            );
        } else {
            // Mark all of this user's inbox read
            $db->execute(
                "UPDATE crm_messages SET is_read=1
                 WHERE direction='received' AND is_read=0
                   AND LOWER(for_user_email)=LOWER(?)",
                [$sessionEmail]
            );
        }
        echo json_encode(['status' => 'success']);
        exit;
    }

    // ── Reassignment: respond (approve or deny) ───────────────────────────
    if ($action === 'respond_to_reassignment') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $isAdmin      = ($_SESSION['role'] ?? '') === 'admin' || $sessionEmail === 'admin@b2bgrowthexpo.com';
        $requestId    = (int)($_POST['request_id'] ?? 0);
        $response     = ($_POST['response'] ?? '') === 'approve' ? 'approve' : 'deny';

        $req = $db->fetchOne(
            "SELECT * FROM crm_reassignment_requests WHERE request_id = ? AND status = 'pending' LIMIT 1",
            [$requestId]
        );
        if (!$req) {
            echo json_encode(['status' => 'error', 'message' => 'Request not found or already resolved.']);
            exit;
        }

        // Work out who is allowed to respond:
        // "taking" request (initiated by to_user) → the current owner (from_user) responds
        // "giving" request (initiated by from_user) → the new assignee (to_user) responds
        $initiatedBy     = $req['initiated_by_email'] ?? $req['to_user_email'];
        $isTaking        = ($initiatedBy === $req['to_user_email']);
        $expectedResponder = $isTaking ? $req['from_user_email'] : $req['to_user_email'];

        if (!$isAdmin && $sessionEmail !== $expectedResponder) {
            echo json_encode(['status' => 'error', 'message' => 'Not authorised to respond to this request.']);
            exit;
        }

        $db->execute(
            "UPDATE crm_reassignment_requests SET status = ?, responded_at = NOW() WHERE request_id = ?",
            [$response === 'approve' ? 'approved' : 'denied', $requestId]
        );

        $lead     = $db->getLeadByEmail($req['lead_email']);
        $leadName = trim($lead['lead_name'] ?? '') ?: $req['lead_email'];

        // Resolve responder's display name for notification messages
        $responderRow  = $db->fetchOne(
            "SELECT TRIM(CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,''))) AS display_name
             FROM crm_users WHERE email = ? LIMIT 1", [$sessionEmail]
        );
        $responderName = trim($responderRow['display_name'] ?? $sessionEmail);

        if ($response === 'approve') {
            // Reassign the lead to the new user
            $newAssigneeRow = $db->fetchOne(
                "SELECT TRIM(CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,''))) AS display_name
                 FROM crm_users WHERE email = ? LIMIT 1",
                [$req['to_user_email']]
            );
            $newDisplayName = trim($newAssigneeRow['display_name'] ?? $req['to_user_name']);
            $db->updateLeadByEmail($req['lead_email'], ['assigned_to' => $newDisplayName]);

            // Notify the initiator that their request was approved/accepted
            $notifyEmail = $req['initiated_by_email'] ?? $req['to_user_email'];
            if ($isTaking) {
                // Owner approved the taker — notify the taker
                $notifTitle = 'Lead request approved';
                $notifBody  = "{$responderName} approved your request to take the lead \"{$leadName}\". It has been assigned to you.";
            } else {
                // New assignee accepted — notify the giver (owner who initiated)
                $notifTitle = 'Lead assignment accepted';
                $notifBody  = "{$responderName} has accepted the lead \"{$leadName}\" you assigned to them.";
            }
            $db->execute(
                "INSERT INTO crm_notifications (for_user_email, type, title, body, data) VALUES (?,?,?,?,?)",
                [
                    $notifyEmail, 'reassignment_approved',
                    $notifTitle, $notifBody,
                    json_encode(['lead_email' => $req['lead_email'], 'lead_name' => $leadName])
                ]
            );
        } else {
            // Denied / declined — notify the initiator
            $notifyEmail = $req['initiated_by_email'] ?? $req['to_user_email'];
            if ($isTaking) {
                $notifTitle = 'Lead request denied';
                $notifBody  = "{$responderName} denied your request to take the lead \"{$leadName}\".";
            } else {
                $notifTitle = 'Lead assignment declined';
                $notifBody  = "{$responderName} declined the lead \"{$leadName}\" you tried to assign to them.";
            }
            $db->execute(
                "INSERT INTO crm_notifications (for_user_email, type, title, body, data) VALUES (?,?,?,?,?)",
                [
                    $notifyEmail, 'reassignment_denied',
                    $notifTitle, $notifBody,
                    json_encode(['lead_email' => $req['lead_email'], 'lead_name' => $leadName])
                ]
            );
        }

        echo json_encode(['status' => 'success', 'response' => $response]);
        exit;
    }

    // ── User mail settings: save SMTP + IMAP credentials ─────────────────
    if ($action === 'save_user_smtp_imap') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $userId = $_SESSION['user_id'] ?? null;
        if (empty($sessionEmail)) {
            echo json_encode(['status' => 'error', 'message' => 'Not authenticated.']);
            exit;
        }

        // Load existing settings first — needed for password preservation and sync-state tracking
        $existingRow = $db->fetchOne(
            "SELECT mail_settings FROM crm_users WHERE email = ? LIMIT 1",
            [$sessionEmail]
        );
        $existing = ($existingRow && !empty($existingRow['mail_settings']))
            ? (json_decode($existingRow['mail_settings'], true) ?: [])
            : [];

        $newImapHost     = trim($_POST['imap_host'] ?? '');
        $newImapUsername = trim($_POST['imap_username'] ?? '');
        // Reset sync state when the IMAP server or account changes
        $imapChanged = ($newImapHost !== ($existing['imap_host'] ?? '')) ||
                       ($newImapUsername !== ($existing['imap_username'] ?? ''));

        $settings = [
            'smtp_host'       => trim($_POST['smtp_host'] ?? ''),
            'smtp_port'       => (int)($_POST['smtp_port'] ?? 465),
            'smtp_username'   => trim($_POST['smtp_username'] ?? ''),
            'smtp_password'   => !empty($_POST['smtp_password'])
                                     ? encrypt_credential(trim($_POST['smtp_password']))
                                     : ($existing['smtp_password'] ?? ''),
            'smtp_encryption' => ($_POST['smtp_encryption'] ?? 'ssl') === 'tls' ? 'tls' : 'ssl',
            'imap_host'       => $newImapHost,
            'imap_port'       => (int)($_POST['imap_port'] ?? 993),
            'imap_username'   => $newImapUsername,
            'imap_password'   => !empty($_POST['imap_password'])
                                     ? encrypt_credential(trim($_POST['imap_password']))
                                     : ($existing['imap_password'] ?? ''),
            'imap_folder'     => trim($_POST['imap_folder'] ?? 'INBOX') ?: 'INBOX',
            'imap_synced'     => !$imapChanged && !empty($existing['imap_synced']),
        ];

        $db->execute(
            "UPDATE crm_users SET mail_settings = ? WHERE email = ?",
            [json_encode($settings), $sessionEmail]
        );

        $hasImap  = !empty($settings['imap_host']) && !empty($settings['imap_username']) && !empty($settings['imap_password']);
        $needSync = $hasImap && !$settings['imap_synced'];
        echo json_encode(['status' => 'success', 'syncing' => $needSync]);
        exit;
    }

    // ── User mail settings: load for current user ─────────────────────────
    if ($action === 'load_user_smtp_imap') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $row = $db->fetchOne(
            "SELECT mail_settings FROM crm_users WHERE email = ? LIMIT 1",
            [$sessionEmail]
        );
        $settings = [];
        if ($row && !empty($row['mail_settings'])) {
            $settings = json_decode($row['mail_settings'], true) ?: [];
            // Never return passwords to the client
            $settings['smtp_password'] = !empty($settings['smtp_password']) ? '••••••••' : '';
            $settings['imap_password'] = !empty($settings['imap_password']) ? '••••••••' : '';
        }
        echo json_encode(['status' => 'success', 'settings' => $settings]);
        exit;
    }

    // ── Messenger: load conversation thread for one lead ──────────────────────
    // ── Messenger: upload attachment file ────────────────────────────────────
    if ($action === 'upload_messenger_file') {
        if (empty($_FILES['file']['tmp_name'])) {
            echo json_encode(['status' => 'error', 'message' => 'No file received.']);
            exit;
        }
        $file    = $_FILES['file'];
        $maxSize = 10 * 1024 * 1024;
        $allowed = ['image/jpeg','image/png','image/gif','image/webp',
                    'application/pdf','application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.ms-excel',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'text/plain','application/zip','application/x-zip-compressed'];
        if ($file['size'] > $maxSize) {
            echo json_encode(['status' => 'error', 'message' => 'File exceeds 10 MB limit.']);
            exit;
        }
        $mime = '';
        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $raw   = $finfo->file($file['tmp_name']);
            $mime  = trim(strtok($raw, ';')); // strip "; charset=..." suffix
        }
        // Extension-based fallback (finfo may return application/octet-stream on some systems)
        if (empty($mime) || $mime === 'application/octet-stream') {
            $extMap = [
                'jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png',
                'gif'=>'image/gif','webp'=>'image/webp','pdf'=>'application/pdf',
                'doc'=>'application/msword',
                'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xls'=>'application/vnd.ms-excel',
                'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'txt'=>'text/plain','zip'=>'application/zip',
            ];
            $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $mime = $extMap[$ext] ?? 'application/octet-stream';
        }
        if (!in_array($mime, $allowed)) {
            echo json_encode(['status' => 'error', 'message' => 'File type not allowed: ' . htmlspecialchars($mime)]);
            exit;
        }
        $subDir = date('Ym');
        $dir    = __DIR__ . '/uploads/messenger/' . $subDir . '/';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $ext      = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $token    = bin2hex(random_bytes(12)) . ($ext ? '.' . preg_replace('/[^a-z0-9]/i', '', $ext) : '');
        $relPath  = 'uploads/messenger/' . $subDir . '/' . $token;
        if (!move_uploaded_file($file['tmp_name'], $dir . $token)) {
            echo json_encode(['status' => 'error', 'message' => 'Could not save file.']);
            exit;
        }
        echo json_encode([
            'status' => 'success',
            'token'  => $relPath,
            'name'   => htmlspecialchars($file['name'], ENT_QUOTES),
            'size'   => $file['size'],
            'mime'   => $mime,
            'url'    => (defined('SITE_URL') ? SITE_URL : '') . '/' . $relPath,
        ]);
        exit;
    }

    if ($action === 'fetch_messages') {
        $email  = trim($_POST['email'] ?? '');
        $folder = trim($_POST['folder'] ?? '');
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid email.']);
            exit;
        }
        if ($folder === 'bin') {
            // Bin view: show only binned messages so the user can review before permanently deleting
            $messages = $db->fetchAll(
                "SELECT message_id, direction, channel, body, sent_by, created_at, delivery_status,
                        subject, cc, to_addresses, attachments, is_html
                 FROM crm_messages WHERE lead_email = ? AND folder='bin'
                 ORDER BY created_at ASC",
                [$email]
            );
        } else {
            // All other folders: show the full conversation thread (no drafts, no bin)
            $messages = $db->fetchAll(
                "SELECT message_id, direction, channel, body, sent_by, created_at, delivery_status,
                        subject, cc, to_addresses, attachments, is_html
                 FROM crm_messages WHERE lead_email = ?
                   AND folder NOT IN ('draft', 'bin')
                 ORDER BY created_at ASC",
                [$email]
            );
        }
        echo json_encode(['status' => 'success', 'messages' => $messages]);
        exit;
    }

    // ── Messenger: save a new message ─────────────────────────────────────────
    if ($action === 'send_message') {
        $email     = trim($_POST['email'] ?? '');
        $body      = trim($_POST['body'] ?? '');
        $direction = $_POST['direction'] ?? 'sent';
        $channel   = $_POST['channel'] ?? 'note';
        // New rich-compose fields
        $subject     = trim($_POST['subject'] ?? '');
        $ccJson      = $_POST['cc']           ?? '[]';
        $bccJson     = $_POST['bcc']          ?? '[]';
        $toExtraJson = $_POST['to_extra']     ?? '[]';
        $toAddrJson  = $_POST['to_addresses'] ?? '[]';
        $isHtml      = (int)($_POST['is_html'] ?? 0);
        $attJson     = $_POST['attachments']  ?? '[]';
        $ccList      = json_decode($ccJson,      true) ?: [];
        $bccList     = json_decode($bccJson,     true) ?: [];
        $toExtraList = json_decode($toExtraJson, true) ?: [];
        $toAddrList  = json_decode($toAddrJson,  true) ?: [];
        $attachments = json_decode($attJson,     true) ?: [];

        // Email channel requires a valid email address.
        // WhatsApp/SMS/note channels use the identifier (phone or email) as the contact key.
        if (empty($email)) {
            echo json_encode(['status' => 'error', 'message' => 'Recipient is required.']);
            exit;
        }
        if ($channel === 'email' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid email address.']);
            exit;
        }
        if (empty($body) && empty($attachments)) {
            echo json_encode(['status' => 'error', 'message' => 'Message body is required.']);
            exit;
        }

        // Build email threading headers if this belongs to an existing subject thread
        $inReplyTo  = null;
        $references = null;
        if ($channel === 'email' && !empty($subject)) {
            $normSubj = strtolower(trim(preg_replace('/^(re|fwd?|fw):\s*/i', '', $subject)));
            $prevMsgs = $db->fetchAll(
                "SELECT smtp_message_id, subject FROM crm_messages
                 WHERE lead_email = ? AND channel = 'email' AND smtp_message_id IS NOT NULL
                 ORDER BY created_at ASC",
                [$email]
            );
            $threadIds = [];
            foreach ($prevMsgs as $m) {
                $mNorm = strtolower(trim(preg_replace('/^(re|fwd?|fw):\s*/i', '', $m['subject'] ?? '')));
                if ($mNorm === $normSubj) $threadIds[] = $m['smtp_message_id'];
            }
            if (!empty($threadIds)) {
                $inReplyTo  = end($threadIds);
                $references = implode(' ', $threadIds);
            }
        }

        $direction    = in_array($direction, ['sent', 'received']) ? $direction : 'sent';
        $channel      = in_array($channel, ['whatsapp', 'sms', 'email', 'note']) ? $channel : 'note';
        $sentBy       = $_SESSION['username'] ?? ($_SESSION['email'] ?? 'Staff');
        $sessionEmail = $_SESSION['email'] ?? '';

        $initStatus = ($direction === 'sent' && $channel !== 'note') ? 'pending' : 'log_only';

        $msgFolder    = ($direction === 'sent' && $channel !== 'note') ? 'sent' : 'inbox';
        // for_user_email: for outbound messages, tag the sender's email so the sent-folder
        // filter works even when sent_by stores a display name rather than an email address.
        $forUserEmail = ($direction === 'sent') ? $sessionEmail : null;
        $stmt = $db->execute(
            "INSERT INTO crm_messages
                (lead_email, direction, channel, body, sent_by, delivery_status,
                 subject, cc, bcc, to_addresses, attachments, is_html, folder, for_user_email)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $email, $direction, $channel, $body, $sentBy, $initStatus,
                $subject ?: null,
                $ccList      ? json_encode($ccList)      : null,
                $bccList     ? json_encode($bccList)     : null,
                $toAddrList  ? json_encode($toAddrList)  : null,
                $attachments ? json_encode($attachments) : null,
                $isHtml,
                $msgFolder,
                $forUserEmail ?: null,
            ]
        );

        if (!$stmt) {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save message.']);
            exit;
        }

        $msgId = $db->fetchOne("SELECT LAST_INSERT_ID() AS id")['id'] ?? 0;
        $deliveryStatus = $initStatus;

        // Attempt real delivery for outbound non-note messages
        if ($direction === 'sent' && $channel !== 'note') {
            $lead     = $db->getLeadByEmail($email);
            $toPhoneOverride = trim($_POST['to_phone'] ?? '');
            $toPhone  = !empty($toPhoneOverride) ? $toPhoneOverride : ($lead['mobile'] ?? '');
            $smtpCreds = null;
            if ($channel === 'email') {
                $senderRow = $db->fetchOne(
                    "SELECT mail_settings,
                            TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS display_name
                     FROM crm_users WHERE email = ? LIMIT 1",
                    [$_SESSION['email'] ?? '']
                );
                $smtpCreds = smtp_creds_from_mail_settings(
                    $senderRow['mail_settings'] ?? null,
                    $senderRow['display_name'] ?? ''
                );
            }
            $msgOpts = [
                'subject'     => $subject,
                'cc'          => $ccList,
                'bcc'         => $bccList,
                'to_extra'    => $toExtraList,
                'is_html'     => $isHtml,
                'attachments' => $attachments,
                'in_reply_to' => $inReplyTo,
                'references'  => $references,
            ];
            $result   = messenger_send($channel, $email, $toPhone, $body, $smtpCreds, $msgOpts);
            $deliveryStatus = $result['status'];
            $db->execute(
                "UPDATE crm_messages SET delivery_status = ? WHERE message_id = ?",
                [$deliveryStatus, $msgId]
            );
            if ($channel === 'email' && !empty($result['smtp_message_id'])) {
                $db->execute(
                    "UPDATE crm_messages SET smtp_message_id = ? WHERE message_id = ?",
                    [$result['smtp_message_id'], $msgId]
                );
            }

            // Increment activity counters on the lead
            if ($lead) {
                $upd = [];
                if ($channel === 'whatsapp') $upd['whatsapp_count'] = ($lead['whatsapp_count'] ?? 0) + 1;
                if ($channel === 'email')    { $upd['email_count'] = ($lead['email_count'] ?? 0) + 1; $upd['email_sent_date'] = date('Y-m-d H:i:s'); }
                if (!empty($upd)) $db->updateLeadByEmail($email, $upd);
            }
        } elseif ($direction === 'sent') {
            // note channel — still increment if needed (none currently)
        }

        // Delete any saved draft for this lead when email is sent successfully
        if ($channel === 'email' && $deliveryStatus !== 'failed') {
            $db->execute("DELETE FROM crm_messages WHERE LOWER(lead_email)=LOWER(?) AND channel='email' AND folder='draft'", [$email]);
        }

        echo json_encode([
            'status'          => 'success',
            'message_id'      => $msgId,
            'delivery_status' => $deliveryStatus,
        ]);
        exit;
    }

    // ── Messenger: poll IMAP inbox for incoming lead replies ─────────────
    if ($action === 'poll_imap') {
        $sessionEmail = $_SESSION['email'] ?? '';
        if (empty($sessionEmail)) { echo json_encode(['status'=>'ok','imported'=>0]); exit; }

        $userRow = $db->fetchOne("SELECT mail_settings FROM crm_users WHERE email = ? LIMIT 1", [$sessionEmail]);
        $s = ($userRow && !empty($userRow['mail_settings'])) ? (json_decode($userRow['mail_settings'], true) ?: []) : [];
        if (empty($s['imap_host']) || empty($s['imap_username']) || empty($s['imap_password'])) {
            echo json_encode(['status'=>'ok','imported'=>0]);
            exit;
        }

        $imapHost   = $s['imap_host'];
        $imapPort   = (int)($s['imap_port'] ?? 993);
        $imapUser   = $s['imap_username'];
        $imapPass   = decrypt_credential($s['imap_password']);
        $imapFolder = $s['imap_folder'] ?? 'INBOX';

        $mailbox = '{' . $imapHost . ':' . $imapPort . '/imap/ssl/novalidate-cert}' . $imapFolder;
        $imap    = @imap_open($mailbox, $imapUser, $imapPass, 0, 1, ['DISABLE_AUTHENTICATOR' => 'GSSAPI']);
        if (!$imap) {
            echo json_encode(['status'=>'ok','imported'=>0,'error'=>imap_last_error()]);
            exit;
        }

        $decodeBody = function(string $raw, int $enc): string {
            if ($enc === 3) return base64_decode(str_replace(["\r","\n"], '', $raw));
            if ($enc === 4) return quoted_printable_decode($raw);
            return $raw;
        };
        $getCharset = function($part): ?string {
            foreach (($part->parameters ?? []) as $p) {
                if (strtolower($p->attribute) === 'charset') return strtoupper($p->value);
            }
            return null;
        };
        $inlineImages    = []; // cid → 'data:image/TYPE;base64,B64'
        $fileAttachments = []; // [['name'=>…,'url'=>…,'mime'=>…]]
        $attDir          = __DIR__ . '/uploads/email-attachments';

        $walkParts = null;
        $walkParts = function($imap, int $n, array $parts, string $pfx, string &$plain, string &$html)
            use (&$walkParts, $decodeBody, $getCharset, &$inlineImages, &$fileAttachments, $attDir): void {
            foreach ($parts as $i => $part) {
                $sec  = $pfx === '' ? (string)($i+1) : ($pfx.'.'.($i+1));
                $type = (int)($part->type ?? 9);
                $disp = strtolower($part->disposition ?? '');
                $cid  = !empty($part->id) ? trim($part->id, '<> ') : null;

                // Filename from dparameters or parameters
                $filename = null;
                foreach (($part->dparameters ?? []) as $dp) {
                    if (strtolower($dp->attribute) === 'filename') { $filename = $dp->value; break; }
                }
                if (!$filename) {
                    foreach (($part->parameters ?? []) as $p) {
                        if (strtolower($p->attribute) === 'name') { $filename = $p->value; break; }
                    }
                }

                if ($type === 0) { // TEXT part
                    $text = $decodeBody((string)@imap_fetchbody($imap, $n, $sec), (int)($part->encoding ?? 0));
                    $cs   = $getCharset($part);
                    if ($cs && $cs !== 'UTF-8') $text = @mb_convert_encoding($text, 'UTF-8', $cs) ?: $text;
                    strtolower($part->subtype ?? '') === 'html' ? ($html .= $text) : ($plain .= $text);

                } elseif ($type === 5 && $cid) { // IMAGE with Content-ID (inline)
                    $raw = (string)@imap_fetchbody($imap, $n, $sec);
                    $enc = (int)($part->encoding ?? 0);
                    // Encoding 3 = BASE64 — reuse raw base64 directly; otherwise decode then re-encode
                    $b64 = ($enc === 3)
                        ? str_replace(["\r","\n"," "], '', $raw)
                        : base64_encode($decodeBody($raw, $enc));
                    $mime = 'image/' . strtolower($part->subtype ?? 'jpeg');
                    $inlineImages[$cid] = 'data:' . $mime . ';base64,' . $b64;

                } elseif ($disp === 'attachment' && $filename) { // File attachment
                    $raw      = (string)@imap_fetchbody($imap, $n, $sec);
                    $decoded  = $decodeBody($raw, (int)($part->encoding ?? 0));
                    $safeName = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $filename);
                    $unique   = uniqid('', true) . '_' . $safeName;
                    @mkdir($attDir, 0755, true);
                    file_put_contents($attDir . '/' . $unique, $decoded);
                    $typeMap  = [0=>'text',1=>'multipart',2=>'message',3=>'application',4=>'audio',5=>'image',6=>'video'];
                    $mime     = ($typeMap[$type] ?? 'application') . '/' . strtolower($part->subtype ?? 'octet-stream');
                    $fileAttachments[] = ['name' => $filename, 'url' => 'uploads/email-attachments/' . $unique, 'mime' => $mime];

                } elseif (isset($part->parts)) {
                    $walkParts($imap, $n, $part->parts, $sec, $plain, $html);
                }
            }
        };

        $isSynced = !empty($s['imap_synced']);
        if (!$isSynced) @set_time_limit(120); // Allow extra time for initial full-history sync

        // Incremental: last 7 days. Full sync (first setup or account change): everything.
        $searchStr = $isSynced ? ('SINCE ' . date('d-M-Y', strtotime('-7 days'))) : 'ALL';
        $uids = @imap_search($imap, $searchStr, SE_UID) ?: [];
        rsort($uids); // Newest first
        $imported = 0;

        foreach ($uids as $uid) {
            if ($db->fetchOne("SELECT 1 FROM crm_messages WHERE imap_uid=? AND direction='received' LIMIT 1", [$uid])) continue;

            $msgNum = @imap_msgno($imap, $uid);
            if (!$msgNum) continue;

            $header = @imap_headerinfo($imap, $msgNum);
            if (!$header) continue;
            $fromObj = $header->from[0] ?? null;
            if (!$fromObj) continue;
            $fromEmail = strtolower(trim(($fromObj->mailbox ?? '').'@'.($fromObj->host ?? '')));
            if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) continue;

            $lead = $db->fetchOne("SELECT email FROM crm_leads WHERE LOWER(email) = ? LIMIT 1", [$fromEmail]);

            // If sender isn't a known lead, try to match via In-Reply-To / References headers
            if (!$lead) {
                $rawHdr = @imap_fetchheader($imap, $msgNum) ?: '';
                $threadMsgIds = [];
                if (preg_match('/^In-Reply-To:\s*(.+)$/mi', $rawHdr, $hm)) {
                    preg_match_all('/<[^>]+>/', $hm[1], $idm);
                    $threadMsgIds = array_merge($threadMsgIds, $idm[0]);
                }
                if (preg_match('/^References:\s*([\s\S]+?)(?=\r?\n\S|\z)/mi', $rawHdr, $hm)) {
                    preg_match_all('/<[^>]+>/', $hm[1], $idm);
                    $threadMsgIds = array_merge($threadMsgIds, $idm[0]);
                }
                foreach (array_unique($threadMsgIds) as $threadId) {
                    $threadMsg = $db->fetchOne(
                        "SELECT lead_email FROM crm_messages WHERE smtp_message_id = ? LIMIT 1",
                        [trim($threadId)]
                    );
                    if ($threadMsg) {
                        $lead = ['email' => $threadMsg['lead_email']];
                        break;
                    }
                }
            }

            // Still no match — auto-create a contact so the email shows with a name
            if (!$lead) {
                $senderDisplay = !empty($fromObj->personal)
                    ? @imap_utf8((string)$fromObj->personal)
                    : explode('@', $fromEmail)[0];
                $alreadyContact = $db->fetchOne(
                    "SELECT email FROM crm_leads WHERE LOWER(email) = ? LIMIT 1",
                    [$fromEmail]
                );
                if (!$alreadyContact) {
                    $db->execute(
                        "INSERT INTO crm_leads (email, lead_name, lead_source) VALUES (?, ?, 'Email')",
                        [$fromEmail, $senderDisplay]
                    );
                }
                $lead = ['email' => $fromEmail];
            }

            $inlineImages = []; $fileAttachments = [];
            $structure = @imap_fetchstructure($imap, $msgNum);
            $plain = ''; $html = '';
            if ($structure) {
                if (!isset($structure->parts)) {
                    $text = $decodeBody((string)@imap_body($imap, $msgNum), (int)($structure->encoding ?? 0));
                    $cs   = $getCharset($structure);
                    if ($cs && $cs !== 'UTF-8') $text = @mb_convert_encoding($text, 'UTF-8', $cs) ?: $text;
                    strtolower($structure->subtype ?? '') === 'html' ? ($html = $text) : ($plain = $text);
                } else {
                    $walkParts($imap, $msgNum, $structure->parts, '', $plain, $html);
                }
            }

            // Replace cid: references with inline data URIs
            if ($html && $inlineImages) {
                foreach ($inlineImages as $cid => $dataUri) {
                    $html = str_replace('cid:' . $cid, $dataUri, $html);
                }
            }

            $body      = !empty($html) ? $html : ($plain ?: '[No readable content]');
            $isHtml    = !empty($html) ? 1 : 0;
            $subject   = ($header->subject ?? '') !== '' ? imap_utf8($header->subject) : null;
            $smtpMsgId = !empty($header->message_id) ? trim($header->message_id) : null;
            $attachJson = !empty($fileAttachments) ? json_encode($fileAttachments) : null;
            $ts = strtotime($header->date ?? '');
            $msgDate = $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');

            $db->execute(
                "INSERT INTO crm_messages
                    (lead_email, direction, channel, body, sent_by, delivery_status, imap_uid, is_html, subject, is_read, smtp_message_id, folder, for_user_email, attachments, created_at)
                 VALUES (?, 'received', 'email', ?, ?, 'log_only', ?, ?, ?, 0, ?, 'inbox', ?, ?, ?)",
                [$lead['email'], $body, $fromEmail, $uid, $isHtml, $subject, $smtpMsgId, $sessionEmail, $attachJson, $msgDate]
            );
            $imported++;
        }

        // ── Poll Sent folder using the same connection (imap_reopen, no extra connect) ──
        $serverPath    = '{' . $imapHost . ':' . $imapPort . '/imap/ssl/novalidate-cert}';
        $sentFolderFull = null;
        $allBoxes = @imap_list($imap, $serverPath, '*') ?: [];
        foreach ($allBoxes as $box) {
            $name = strtolower(str_replace($serverPath, '', $box));
            if (in_array($name, ['inbox.sent', 'sent', 'sent items', 'sent messages'])) {
                $sentFolderFull = $box;
                break;
            }
        }

        if ($sentFolderFull && @imap_reopen($imap, $sentFolderFull)) {
            $sentSearch = $isSynced ? ('SINCE ' . date('d-M-Y', strtotime('-7 days'))) : 'ALL';
            $sentUids   = @imap_search($imap, $sentSearch, SE_UID) ?: [];

            foreach ($sentUids as $sUid) {
                // No UID-level skip: same UID can have multiple recipients; per-recipient
                // dedup (smtp_message_id + lead_email) handles duplicates correctly.

                $sMsgNum = @imap_msgno($imap, $sUid);
                if (!$sMsgNum) continue;

                $sHeader = @imap_headerinfo($imap, $sMsgNum);
                if (!$sHeader) continue;

                $sMsgId = !empty($sHeader->message_id) ? trim($sHeader->message_id) : null;
                $sToList = $sHeader->to ?? [];
                if (empty($sToList)) continue;

                // Parse body once per UID (shared across all recipients of the same email)
                $inlineImages = []; $fileAttachments = [];
                $sStructure = @imap_fetchstructure($imap, $sMsgNum);
                $sPlain = ''; $sHtml = '';
                if ($sStructure) {
                    if (!isset($sStructure->parts)) {
                        $text = $decodeBody((string)@imap_body($imap, $sMsgNum), (int)($sStructure->encoding ?? 0));
                        $cs   = $getCharset($sStructure);
                        if ($cs && $cs !== 'UTF-8') $text = @mb_convert_encoding($text, 'UTF-8', $cs) ?: $text;
                        strtolower($sStructure->subtype ?? '') === 'html' ? ($sHtml = $text) : ($sPlain = $text);
                    } else {
                        $walkParts($imap, $sMsgNum, $sStructure->parts, '', $sPlain, $sHtml);
                    }
                }
                if ($sHtml && $inlineImages) {
                    foreach ($inlineImages as $cid => $dataUri) {
                        $sHtml = str_replace('cid:' . $cid, $dataUri, $sHtml);
                    }
                }
                $sBody    = !empty($sHtml) ? $sHtml : ($sPlain ?: (!empty($fileAttachments) ? '[Attachment]' : ''));
                if (!$sBody) continue; // skip if truly empty and no attachments
                $sIsHtml  = !empty($sHtml) ? 1 : 0;
                $sSubj    = ($sHeader->subject ?? '') !== '' ? imap_utf8($sHeader->subject) : null;
                $sAttJson = !empty($fileAttachments) ? json_encode($fileAttachments) : null;
                $sTs = strtotime($sHeader->date ?? '');
                $sMsgDate = $sTs ? date('Y-m-d H:i:s', $sTs) : date('Y-m-d H:i:s');

                // Insert once per recipient so group emails appear in every contact's thread
                foreach ($sToList as $sToObj) {
                    $toEmail = strtolower(trim(($sToObj->mailbox ?? '') . '@' . ($sToObj->host ?? '')));
                    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL) || $toEmail === strtolower($imapUser)) continue;

                    // Dedup per recipient: only skip if this exact message+recipient already stored
                    if ($sMsgId && $db->fetchOne(
                        "SELECT 1 FROM crm_messages WHERE smtp_message_id=? AND direction='sent' AND LOWER(lead_email)=LOWER(?) LIMIT 1",
                        [$sMsgId, $toEmail]
                    )) continue;

                    $toLead = $db->fetchOne("SELECT email FROM crm_leads WHERE LOWER(email) = ? LIMIT 1", [$toEmail]);
                    if (!$toLead) {
                        $toName = !empty($sToObj->personal) ? @imap_utf8((string)$sToObj->personal) : explode('@', $toEmail)[0];
                        $db->execute("INSERT IGNORE INTO crm_leads (email, lead_name, lead_source) VALUES (?, ?, 'Email')", [$toEmail, $toName]);
                        $toLead = ['email' => $toEmail];
                    }

                    $db->execute(
                        "INSERT INTO crm_messages
                            (lead_email, direction, channel, body, sent_by, delivery_status, imap_uid, is_html, subject, is_read, smtp_message_id, folder, for_user_email, attachments, created_at)
                         VALUES (?, 'sent', 'email', ?, ?, 'log_only', ?, ?, ?, 1, ?, 'sent', ?, ?, ?)",
                        [$toLead['email'], $sBody, $sessionEmail, $sUid, $sIsHtml, $sSubj, $sMsgId, $sessionEmail, $sAttJson, $sMsgDate]
                    );
                    $imported++;
                }
            }
        }

        imap_close($imap);

        // After the initial full sync, mark the mailbox as synced so future polls
        // only fetch the last 7 days (much faster).
        if (!$isSynced) {
            $s['imap_synced'] = true;
            $db->execute(
                "UPDATE crm_users SET mail_settings = ? WHERE email = ?",
                [json_encode($s), $sessionEmail]
            );
        }

        echo json_encode(['status'=>'ok','imported'=>$imported]);
        exit;
    }

    // ── Inbox: fetch all email messages with lead info ────────────────────
    if ($action === 'fetch_inbox') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $folder = $_POST['folder'] ?? 'inbox'; // inbox | sent | all
        $filter = $_POST['filter'] ?? 'all';   // all | leads | unknown
        $search = trim($_POST['search'] ?? '');
        $page   = max(1, (int)($_POST['page'] ?? 1));
        $limit  = 50;
        $offset = ($page - 1) * $limit;
        $params = [];

        $where = ["m.channel = 'email'"];
        if ($folder === 'inbox') {
            $where[] = "m.direction = 'received'";
            $where[] = "LOWER(m.for_user_email) = LOWER(?)";
            $params[] = $sessionEmail;
        } elseif ($folder === 'sent') {
            $where[] = "m.direction = 'sent'";
            $where[] = "LOWER(m.sent_by) = LOWER(?)";
            $params[] = $sessionEmail;
        }

        if ($filter === 'leads')   $where[] = "l.email IS NOT NULL";
        elseif ($filter === 'unknown') $where[] = "l.email IS NULL";

        if ($search !== '') {
            $like = '%' . str_replace(['%','_'], ['\\%','\\_'], $search) . '%';
            $where[] = "(m.subject LIKE ? OR m.lead_email LIKE ? OR l.first_name LIKE ? OR l.last_name LIKE ? OR l.company_name LIKE ?)";
            $params = array_merge($params, [$like, $like, $like, $like, $like]);
        }

        $whereSql = implode(' AND ', $where);
        $listParams = array_merge($params, [$limit, $offset]);

        $emails = $db->fetchAll(
            "SELECT m.message_id, m.lead_email, m.direction, m.channel,
                    m.body, m.sent_by, m.created_at, m.delivery_status,
                    m.subject, m.cc, m.to_addresses, m.is_html, m.is_read,
                    m.smtp_message_id,
                    l.first_name, l.last_name, l.company_name
             FROM crm_messages m
             LEFT JOIN crm_leads l ON LOWER(l.email) = LOWER(m.lead_email)
             WHERE {$whereSql}
             ORDER BY m.created_at DESC
             LIMIT ? OFFSET ?",
            $listParams
        );

        foreach ($emails as &$e) {
            $snippet = strip_tags(html_entity_decode($e['body'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $snippet = preg_replace('/\s+/', ' ', $snippet);
            $e['snippet'] = mb_substr(trim($snippet), 0, 140);
            unset($e['body']);
        }
        unset($e);

        // Badge counts scoped to this user's received messages
        $countBase = "SELECT COUNT(*) AS n FROM crm_messages m LEFT JOIN crm_leads l ON LOWER(l.email)=LOWER(m.lead_email) WHERE m.channel='email' AND m.is_read=0 AND LOWER(m.for_user_email)=LOWER(?)";
        $counts = [
            'inbox_unread'   => (int)($db->fetchOne($countBase . " AND m.direction='received'", [$sessionEmail])['n'] ?? 0),
            'leads_unread'   => (int)($db->fetchOne($countBase . " AND m.direction='received' AND l.email IS NOT NULL", [$sessionEmail])['n'] ?? 0),
            'unknown_unread' => (int)($db->fetchOne($countBase . " AND m.direction='received' AND l.email IS NULL", [$sessionEmail])['n'] ?? 0),
        ];

        echo json_encode(['status' => 'success', 'emails' => $emails, 'page' => $page, 'counts' => $counts]);
        exit;
    }

    // ── Inbox: fetch single email body ────────────────────────────────────
    if ($action === 'fetch_inbox_message') {
        $msgId = (int)($_POST['message_id'] ?? 0);
        if (!$msgId) { echo json_encode(['status' => 'error']); exit; }
        $msg = $db->fetchOne(
            "SELECT m.*, l.first_name, l.last_name, l.company_name
             FROM crm_messages m
             LEFT JOIN crm_leads l ON LOWER(l.email) = LOWER(m.lead_email)
             WHERE m.message_id = ? LIMIT 1",
            [$msgId]
        );
        if (!$msg) { echo json_encode(['status' => 'error', 'message' => 'Not found']); exit; }
        // Mark as read
        if (!(int)$msg['is_read']) {
            $db->execute("UPDATE crm_messages SET is_read=1 WHERE message_id=?", [$msgId]);
        }
        echo json_encode(['status' => 'success', 'message' => $msg]);
        exit;
    }

    // ── Inbox: threaded list for messenger sidebar ────────────────────────
    if ($action === 'fetch_inbox_threads') {
        $sessionEmail = $_SESSION['email'] ?? '';
        $folder = $_POST['folder'] ?? 'inbox';
        $status = $_POST['status'] ?? 'all'; // all | unread
        $search = trim($_POST['search'] ?? '');
        $validFolders = ['inbox','sent','bin','draft'];
        if (!in_array($folder, $validFolders)) $folder = 'inbox';

        $searchWhere  = '';
        $searchParams = [];
        if ($search !== '') {
            $like = '%' . str_replace(['%','_'], ['\\%','\\_'], $search) . '%';
            $searchWhere  = "AND (m.lead_email LIKE ? OR COALESCE(l.lead_name,'') LIKE ? OR COALESCE(l.company_name,'') LIKE ?)";
            $searchParams = [$like, $like, $like];
        }

        // Each folder is scoped to the logged-in user so that every user sees
        // only their own emails — exactly like Outlook or Gmail.
        if ($folder === 'inbox') {
            $subCond   = "channel != 'note' AND direction='received' AND folder NOT IN ('draft','bin','sent') AND LOWER(for_user_email) = LOWER(?)";
            $outCond   = "m.channel != 'note' AND m.direction='received' AND m.folder NOT IN ('draft','bin','sent') AND LOWER(m.for_user_email) = LOWER(?)";
            $ucCond    = "channel != 'note' AND direction='received' AND folder NOT IN ('draft','bin','sent') AND LOWER(for_user_email) = LOWER(?)";
            $subParams = [$sessionEmail, $sessionEmail, $sessionEmail];
        } elseif ($folder === 'sent') {
            // Match by for_user_email (set on new messages) OR sent_by (fallback for old messages
            // where sent_by stored a display name instead of the sender's email address).
            $subCond   = "channel != 'note' AND direction='sent' AND folder NOT IN ('draft','bin') AND (LOWER(for_user_email) = LOWER(?) OR LOWER(sent_by) = LOWER(?))";
            $outCond   = "m.channel != 'note' AND m.direction='sent' AND m.folder NOT IN ('draft','bin') AND (LOWER(m.for_user_email) = LOWER(?) OR LOWER(m.sent_by) = LOWER(?))";
            $ucCond    = "channel != 'note' AND direction='sent' AND folder NOT IN ('draft','bin') AND (LOWER(for_user_email) = LOWER(?) OR LOWER(sent_by) = LOWER(?))";
            $subParams = [$sessionEmail, $sessionEmail,
                          $sessionEmail, $sessionEmail,
                          $sessionEmail, $sessionEmail];
        } elseif ($folder === 'draft') {
            $subCond   = "channel='email' AND folder='draft' AND LOWER(sent_by) = LOWER(?)";
            $outCond   = "m.channel='email' AND m.folder='draft' AND LOWER(m.sent_by) = LOWER(?)";
            $ucCond    = "channel='email' AND folder='draft' AND LOWER(sent_by) = LOWER(?)";
            $subParams = [$sessionEmail, $sessionEmail, $sessionEmail];
        } else {
            // bin — messages the user received OR sent
            $subCond   = "channel != 'note' AND folder=? AND (LOWER(for_user_email) = LOWER(?) OR LOWER(sent_by) = LOWER(?))";
            $outCond   = "m.channel != 'note' AND m.folder=? AND (LOWER(m.for_user_email) = LOWER(?) OR LOWER(m.sent_by) = LOWER(?))";
            $ucCond    = "channel != 'note' AND folder=? AND (LOWER(for_user_email) = LOWER(?) OR LOWER(sent_by) = LOWER(?))";
            $subParams = [$folder, $sessionEmail, $sessionEmail,
                          $folder, $sessionEmail, $sessionEmail,
                          $folder, $sessionEmail, $sessionEmail];
        }

        $threads = $db->fetchAll(
            "SELECT m.lead_email, m.subject, m.body, m.direction, m.channel, m.created_at, m.is_read, m.message_id,
                    COALESCE(l.lead_name,'') AS first_name, '' AS last_name,
                    COALESCE(l.company_name,'') AS company_name,
                    COALESCE(l.mobile, m.lead_email) AS mobile,
                    COALESCE(uc.unread_count, 0) AS unread_count
             FROM crm_messages m
             INNER JOIN (
                 SELECT LOWER(lead_email) AS le, MAX(message_id) AS max_id
                 FROM crm_messages WHERE {$subCond}
                 GROUP BY LOWER(lead_email)
             ) latest ON LOWER(m.lead_email)=latest.le AND m.message_id=latest.max_id
             LEFT JOIN crm_leads l ON LOWER(l.email)=LOWER(m.lead_email)
             LEFT JOIN (
                 SELECT LOWER(lead_email) AS le,
                        SUM(CASE WHEN is_read=0 AND direction='received' THEN 1 ELSE 0 END) AS unread_count
                 FROM crm_messages WHERE {$ucCond}
                 GROUP BY LOWER(lead_email)
             ) uc ON LOWER(m.lead_email)=uc.le
             WHERE {$outCond} $searchWhere
             ORDER BY m.created_at DESC LIMIT 200",
            array_merge($subParams, $searchParams)
        );

        foreach ($threads as &$t) {
            $raw = $t['body'] ?? '';
            $raw = preg_replace('/<(style|script|head)[^>]*>.*?<\/\1>/si', '', $raw);
            $raw = strip_tags(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $t['snippet'] = mb_substr(trim(preg_replace('/\s+/', ' ', $raw)), 0, 60);
            unset($t['body']);
            if ($status === 'unread' && (int)$t['unread_count'] === 0) {
                $t = null; // mark for removal
            }
        }
        unset($t);
        $threads = array_values(array_filter($threads));

        echo json_encode(['status' => 'success', 'threads' => $threads]);
        exit;
    }

    // ── Inbox: move thread to bin ─────────────────────────────────────────
    if ($action === 'bin_thread') {
        $email  = trim($_POST['lead_email'] ?? '');
        $folder = trim($_POST['folder'] ?? '');
        if (!$email) { echo json_encode(['status' => 'error']); exit; }
        if ($folder && in_array($folder, ['inbox', 'sent', 'draft'], true)) {
            $db->execute(
                "UPDATE crm_messages SET folder='bin' WHERE LOWER(lead_email)=LOWER(?) AND channel != 'note' AND folder=?",
                [$email, $folder]
            );
        } else {
            $db->execute(
                "UPDATE crm_messages SET folder='bin' WHERE LOWER(lead_email)=LOWER(?) AND channel != 'note' AND folder!='bin'",
                [$email]
            );
        }
        echo json_encode(['status' => 'success']);
        exit;
    }

    // ── Inbox: restore thread from bin to original folder ─────────────────
    if ($action === 'restore_thread') {
        $email = trim($_POST['lead_email'] ?? '');
        if (!$email) { echo json_encode(['status' => 'error']); exit; }
        // Restore each binned message to its natural folder based on direction/status
        $db->execute(
            "UPDATE crm_messages
             SET folder = CASE
                 WHEN direction = 'received' THEN 'inbox'
                 WHEN direction = 'sent' AND delivery_status = 'log_only' AND channel = 'email' THEN 'draft'
                 ELSE 'sent'
             END
             WHERE LOWER(lead_email) = LOWER(?) AND folder = 'bin' AND channel != 'note'",
            [$email]
        );
        echo json_encode(['status' => 'success']);
        exit;
    }

    // ── Inbox: permanently delete bin ─────────────────────────────────────
    if ($action === 'empty_bin') {
        $db->execute("DELETE FROM crm_messages WHERE folder='bin' AND channel != 'note'");
        echo json_encode(['status' => 'success']);
        exit;
    }

    // ── Draft: save / update ──────────────────────────────────────────────
    if ($action === 'save_draft') {
        $email   = trim($_POST['lead_email'] ?? '');
        $body    = $_POST['body']    ?? '';
        $subject = trim($_POST['subject'] ?? '');
        $isHtml  = (int)($_POST['is_html'] ?? 1);
        $draftId = (int)($_POST['draft_id'] ?? 0);
        $sentBy  = $_SESSION['username'] ?? ($_SESSION['email'] ?? 'Staff');
        if (!$email) { echo json_encode(['status' => 'error']); exit; }

        if ($draftId > 0) {
            $db->execute(
                "UPDATE crm_messages SET body=?, subject=?, is_html=? WHERE message_id=? AND folder='draft'",
                [$body, $subject ?: null, $isHtml, $draftId]
            );
            echo json_encode(['status' => 'success', 'draft_id' => $draftId]);
        } else {
            $existing = $db->fetchOne(
                "SELECT message_id FROM crm_messages WHERE LOWER(lead_email)=LOWER(?) AND channel='email' AND folder='draft' ORDER BY message_id DESC LIMIT 1",
                [$email]
            );
            if ($existing) {
                $db->execute(
                    "UPDATE crm_messages SET body=?, subject=?, is_html=?, sent_by=? WHERE message_id=?",
                    [$body, $subject ?: null, $isHtml, $sentBy, $existing['message_id']]
                );
                echo json_encode(['status' => 'success', 'draft_id' => (int)$existing['message_id']]);
            } else {
                $db->execute(
                    "INSERT INTO crm_messages (lead_email, channel, direction, body, subject, is_html, folder, delivery_status, sent_by)
                     VALUES (?, 'email', 'sent', ?, ?, ?, 'draft', 'log_only', ?)",
                    [$email, $body, $subject ?: null, $isHtml, $sentBy]
                );
                $newId = $db->fetchOne("SELECT LAST_INSERT_ID() AS id")['id'] ?? 0;
                echo json_encode(['status' => 'success', 'draft_id' => (int)$newId]);
            }
        }
        exit;
    }

    if ($action === 'fetch_lead_registration') {
        $email = trim($_POST['email'] ?? '');
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid email.']);
            exit;
        }

        $lead = $db->getLeadByEmail($email);
        if (!$lead) {
            echo json_encode(['status' => 'error', 'message' => 'Lead not found.']);
            exit;
        }

        echo json_encode(['status' => 'success', 'lead' => $lead]);
        exit;
    }

    if (!isset($_POST['email'])) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Email not provided']);
        exit;
    }

    $email = sanitize($_POST['email']);
    $lead = $db->getLeadByEmail($email);

    if (!$lead) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Lead not found']);
        exit;
    }

    $update_data = [];

    switch ($action) {
        case 'increment_call':
            $update_data['call_count'] = ($lead['call_count'] ?? 0) + 1;
            break;
        case 'increment_email':
            $update_data['email_count'] = $lead['email_count'] + 1;
            $update_data['email_sent_date'] = date('Y-m-d H:i:s');
            break;
        case 'increment_whatsapp':
            $update_data['whatsapp_count'] = $lead['whatsapp_count'] + 1;
            break;
        case 'increment_linkedin':
            $update_data['linkedin_count'] = $lead['linkedin_count'] + 1;
            break;
        case 'save_sumup_link':
            $sumup_link = sanitize($_POST['sumup_link'] ?? '');
            if (empty($sumup_link)) {
                $update_data['sumup_custom_link'] = '';
            } elseif (filter_var($sumup_link, FILTER_VALIDATE_URL)) {
                $update_data['sumup_custom_link'] = $sumup_link;
            } else {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Invalid URL format']);
                exit;
            }
            break;
        case 'update_comment':
            $comment = sanitize($_POST['comment'] ?? '');
            $existing = $lead['comments'] ?? '';
            $timestamp = date('Y-m-d H:i:s');
            $new_comment = $existing . "\n[{$timestamp}] " . $comment;
            $update_data['comments'] = $new_comment;

            $normalized = strtolower($comment);
            if (preg_match('/\b(called|spoken)\b/', $normalized)) {
                $update_data['call_count'] = ($lead['call_count'] ?? 0) + 1;
            }
            if (preg_match('/\b(emails?|emailed|email)\b/', $normalized)) {
                $update_data['email_count'] = $lead['email_count'] + 1;
                $update_data['email_sent_date'] = date('Y-m-d H:i:s');
            }
            if (preg_match('/\b(whatsapp|wad|wa)\b/', $normalized)) {
                $update_data['whatsapp_count'] = $lead['whatsapp_count'] + 1;
            }
            if (strpos($normalized, 'linkedin') !== false) {
                $update_data['linkedin_count'] = $lead['linkedin_count'] + 1;
            }
            if (strpos($normalized, 'confirmed') !== false) {
                $update_data['status_color'] = 'dark_green';
            } elseif (strpos($normalized, 'happy to proceed') !== false) {
                $update_data['status_color'] = 'light_green';
            } elseif (strpos($normalized, 'followup') !== false) {
                $update_data['status_color'] = 'yellow';
            }
            break;
        case 'toggle_meeting_booked':
            $update_data['meeting_booked'] = $lead['meeting_booked'] ? 0 : 1;
            if ($update_data['meeting_booked'] == 1) {
                $update_data['status_color'] = 'yellow';
                sendMeetingBookedNotification($lead);
            }
            break;
        default:
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Unknown action']);
            exit;
    }

    $update_data['next_followup'] = calculateNextFollowupDate();
    $result = $db->updateLeadByEmail($email, $update_data);

    if ($result) {
        $updated_lead = $db->getLeadByEmail($email);
        http_response_code(200);
        echo json_encode([
            'status' => 'success',
            'message' => 'Lead updated successfully',
            'action' => $action,
            'lead' => $updated_lead
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to update lead']);
    }
    exit;
}

function fetchAiLeadMatches($role = 'all', $query = '', $show = '') {
    global $db;

    if (trim($query) === '') {
        return [];
    }

    $filter = buildDashboardViewFilter($role, $show);
    $like = '%' . $query . '%';
    $params = $filter['params'];
    $conditions = [
        'first_name LIKE ?',
        'last_name LIKE ?',
        'company_name LIKE ?',
        'email LIKE ?',
        'mobile LIKE ?',
        'interested_in LIKE ?',
        'reply_status LIKE ?',
        'lead_source LIKE ?',
        'comments LIKE ?',
        'show_name LIKE ?'
    ];

    for ($i = 0; $i < count($conditions); $i++) {
        $params[] = $like;
    }

    $whereClause = $filter['clause'];
    if ($whereClause === '') {
        $whereClause = ' WHERE (' . implode(' OR ', $conditions) . ')';
    } else {
        $whereClause .= ' AND (' . implode(' OR ', $conditions) . ')';
    }

    $querySql = "SELECT lead_name, company_name, email, mobile, interested_in, reply_status, lead_source, show_name, comments FROM crm_leads {$whereClause} ORDER BY lead_date DESC LIMIT 8";
    return $db->fetchAll($querySql, $params);
}

function getGoogleSheetsContext() {
    $sheetTabs = json_decode(GOOGLE_SHEET_TABS, true);
    if (!is_array($sheetTabs)) {
        return '';
    }

    $summary = [];
    foreach ($sheetTabs as $tabKey => $tabInfo) {
        $label = $tabInfo['label'] ?? $tabKey;
        $gid = $tabInfo['gid'] ?? 'unknown';
        $summary[] = "{$label} (gid: {$gid})";
    }

    return implode(', ', $summary);
}

function buildAiSearchPrompt($query, $role, $show, $metrics, $funnel, $sources, $leadMatches, $sheetSummary) {
    $roleLabel = normalizeDashboardView($role);
    if ($roleLabel === 'all') {
        $roleLabel = 'All Leads';
    }
    $showLabel = trim($show) === '' ? 'All Shows' : $show;

    $sourceLines = [];
    foreach ($sources as $key => $value) {
        $sourceLines[] = ucfirst(str_replace('_', ' ', $key)) . ': ' . intval($value);
    }

    $leadLines = [];
    foreach ($leadMatches as $lead) {
        $leadLines[] = trim(sprintf(
            "%s %s | %s | %s | %s | %s",
            $lead['first_name'] ?? '',
            $lead['last_name'] ?? '',
            $lead['company_name'] ?? 'No company',
            $lead['interested_in'] ?? 'No role',
            $lead['reply_status'] ?? 'No status',
            $lead['show_name'] ?? 'No show'
        ));
    }

    $leadSummary = count($leadLines) ? implode("\n", $leadLines) : 'No relevant leads found for the query.';
    $sourceSummary = count($sourceLines) ? implode(', ', $sourceLines) : 'No lead source counts available.';

    return trim("You are a helpful conversational AI assistant for the B2B Growth Expo CRM. The user may ask anything, including general questions or CRM-specific queries. Use the local CRM and dashboard context when answering CRM questions, but feel free to answer general knowledge questions normally.

Selected role filter: {$roleLabel}
Selected show filter: {$showLabel}

Dashboard metrics:
- Total incoming: " . intval($metrics['total_incoming']) . "
- Action required: " . intval($metrics['action_required']) . "
- Nurturing intent: " . intval($metrics['nurturing_intent']) . "
- Confirmed bookings: " . intval($metrics['confirmed_bookings']) . "

Lead funnel counts:
- Fresh: " . intval($funnel['fresh'] ?? 0) . "
- Discussion in Progress: " . intval($funnel['contact_initiated'] ?? 0) . "
- Quotation Sent: " . intval($funnel['happy_to_proceed'] ?? 0) . "
- Deal Confirmed: " . intval($funnel['confirmed'] ?? 0) . "

Lead source counts: {$sourceSummary}

Google Sheets context: {$sheetSummary}

Lead matches for the query:
{$leadSummary}

User question: {$query}

Answer in a concise, user-friendly summary as if you were a chat assistant.");
}

function callGeminiApi($prompt) {
    if (!defined('GEMINI_API_KEY') || empty(GEMINI_API_KEY)) {
        return ['status' => 'error', 'message' => 'Gemini API key is not configured.'];
    }

    $model = GEMINI_MODEL;
    $endpoint = 'https://generativelanguage.googleapis.com/v1/models/' . urlencode($model) . ':generateContent?key=' . urlencode(GEMINI_API_KEY);
    
    $payload = json_encode([
        'contents' => [
            [
                'parts' => [
                    ['text' => $prompt]
                ]
            ]
        ],
        'generationConfig' => [
            'temperature' => 0.35,
            'maxOutputTokens' => 1500
        ]
    ]);

    $headers = ['Content-Type: application/json'];
    $result = callGeminiApiEndpoint($endpoint, $payload, $headers);
    
    return $result;
}

function callGeminiApiEndpoint($endpoint, $payload, array $headers) {
    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($result === false) {
        return ['status' => 'error', 'message' => 'Gemini request failed: ' . $curlError];
    }

    $decoded = json_decode($result, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $raw = trim(preg_replace('/\s+/', ' ', strip_tags($result)));
        return ['status' => 'error', 'message' => 'Unable to parse Gemini response (' . $httpCode . '): ' . ($raw ?: substr($result, 0, 256))];
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $errorMessage = $decoded['error']['message'] ?? 'Gemini API returned HTTP ' . $httpCode;
        if (isset($decoded['error']['details'][0]['@type'])) {
            $errorMessage .= ' (' . $decoded['error']['details'][0]['@type'] . ')';
        }
        return ['status' => 'error', 'message' => $errorMessage];
    }

    $output = '';
    if (isset($decoded['candidates'][0]['content']['parts'][0]['text'])) {
        $output = $decoded['candidates'][0]['content']['parts'][0]['text'];
    } elseif (isset($decoded['candidates'][0]['output'])) {
        $output = $decoded['candidates'][0]['output'];
    } elseif (isset($decoded['output'][0]['content'][0]['text'])) {
        $output = $decoded['output'][0]['content'][0]['text'];
    } elseif (isset($decoded['output']['text'])) {
        $output = $decoded['output']['text'];
    }

    if (trim($output) === '') {
        return ['status' => 'error', 'message' => 'Gemini response did not include text content.'];
    }

    return ['status' => 'success', 'output' => trim($output)];
}

function calculateNextFollowupDate() {
    $tomorrow = new DateTime('tomorrow');
    if ($tomorrow->format('w') == 0) {
        $tomorrow->modify('+1 day');
    }
    return $tomorrow->format('Y-m-d');
}

function sendMeetingBookedNotification($lead) {
    $staff_email = STAFF_NOTIFICATION_EMAIL;
    $subject = '🔔 Meeting Booked - ' . $lead['first_name'] . ' ' . $lead['last_name'];
    $body = "
    <html>
    <head><style>
        body { font-family: Arial, sans-serif; }
        .alert { background: #fff3cd; padding: 15px; border-left: 4px solid #ffc107; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0; }
        th, td { text-align: left; padding: 10px; border-bottom: 1px solid #ddd; }
    </style></head>
    <body>
        <div class='alert'>
            <h2>⚠️ Meeting Booked - Action Required</h2>
            <p>A lead has marked a meeting as booked. Please follow up accordingly.</p>
        </div>
        <table>
            <tr><th>Field</th><th>Value</th></tr>
            <tr><td>Name</td><td>{$lead['first_name']} {$lead['last_name']}</td></tr>
            <tr><td>Email</td><td>{$lead['email']}</td></tr>
            <tr><td>Company</td><td>{$lead['company_name']}</td></tr>
            <tr><td>Designation</td><td>{$lead['designation']}</td></tr>
            <tr><td>Mobile</td><td>{$lead['mobile']}</td></tr>
        </table>
    </body>
    </html>";
    $headers = "MIME-Version: 1.0\r\n";
    $headers .= "Content-type: text/html; charset=UTF-8\r\n";
    $headers .= "From: " . MAIL_FROM_EMAIL . "\r\n";
    mail($staff_email, $subject, $body, $headers);
}

function getRowColor($lead) {
    $comments = strtolower($lead['comments'] ?? '');
    $meeting_booked = intval($lead['meeting_booked'] ?? 0);
    $reply_status = normalizeReplyStatus($lead['reply_status'] ?? '');

    switch ($reply_status) {
        case 'fresh':
            return ['bg' => '#ffffff', 'text' => '#000', 'status' => 'Fresh', 'color_class' => 'fresh'];
        case 'followup initiated':
            return ['bg' => '#ffffff', 'text' => '#000', 'status' => 'Followup Initiated', 'color_class' => 'followup-initiated'];
        case 'discussion in progress':
            return ['bg' => '#fff2cc', 'text' => '#000', 'status' => 'Discussion in Progress', 'color_class' => 'discussion-in-progress'];
        case 'quotation sent':
            return ['bg' => '#d9ead3', 'text' => '#000', 'status' => 'Quotation Sent', 'color_class' => 'quotation-sent'];
        case 'deal confirmed':
            return ['bg' => '#16a34a', 'text' => '#fff', 'status' => 'Deal Confirmed', 'color_class' => 'deal-confirmed'];
        case 'not interested':
            return ['bg' => '#7f1d1d', 'text' => '#fff', 'status' => 'Not Interested', 'color_class' => 'not-interested'];
        case 'not available':
            return ['bg' => '#fecaca', 'text' => '#000', 'status' => 'Not Available', 'color_class' => 'not-available'];
        case 'duplicate entry':
            return ['bg' => '#e2e8f0', 'text' => '#000', 'status' => 'Duplicate Entry', 'color_class' => 'duplicate-entry'];
    }

    if (strpos($comments, 'not available') !== false) {
        return ['bg' => '#fecaca', 'text' => '#000', 'status' => 'Not Available', 'color_class' => 'not-available'];
    }
    if (strpos($comments, 'not interested') !== false) {
        return ['bg' => '#7f1d1d', 'text' => '#fff', 'status' => 'Not Interested', 'color_class' => 'not-interested'];
    }
    if (strpos($comments, 'deal confirmed') !== false || strpos($comments, 'confirmed') !== false) {
        return ['bg' => '#16a34a', 'text' => '#fff', 'status' => 'Deal Confirmed', 'color_class' => 'deal-confirmed'];
    }
    if (strpos($comments, 'quotation sent') !== false || strpos($comments, 'happy to proceed') !== false) {
        return ['bg' => '#d9ead3', 'text' => '#000', 'status' => 'Quotation Sent', 'color_class' => 'quotation-sent'];
    }
    if ($meeting_booked == 1) {
        return ['bg' => '#fff2cc', 'text' => '#000', 'status' => 'Discussion in Progress', 'color_class' => 'discussion-in-progress'];
    }

    return ['bg' => '#ffffff', 'text' => '#000', 'status' => 'Fresh', 'color_class' => 'fresh'];
}

function formatPhoneDisplay($phone) {
    if (strlen($phone) > 20) {
        return substr($phone, 0, 17) . '...';
    }
    return $phone ?: '-';
}

function truncateComment($text, $length = 50) {
    if (strlen($text) > $length) {
        return substr($text, 0, $length) . '...';
    }
    return $text ?: '-';
}

$sheetSummaryCounts = calculateLiveSheetCounts();

$dashboardSegments = [
    'all' => 'All Leads',
    'speakers' => 'Speakers',
    'exhibitors' => 'Exhibitors',
    'pitch_investor' => 'Pitch Investor',
    'sponsors' => 'Sponsors',
    'partners' => 'Partners',
];

$dashboardSegment = $_GET['dashboard_segment'] ?? 'all';
if (!array_key_exists($dashboardSegment, $dashboardSegments)) {
    $dashboardSegment = 'all';
}

function buildDashboardSegmentFilter(string $segment): array {
    $patterns = [
        'speakers' => ['speakers'],
        'exhibitors' => ['exhibitors'],
        'pitch_investor' => ['pitch investor', 'investor pitch'],
        'sponsors_partners' => ['sponsors', 'partners'],
    ];

    if ($segment === 'all' || !isset($patterns[$segment])) {
        return ['clause' => '', 'params' => []];
    }

    $clauses = [];
    $params = [];
    foreach ($patterns[$segment] as $index => $term) {
        $key = 'dashboard_term_' . $index;
        $params[$key] = '%' . mb_strtolower($term) . '%';
        $clauses[] = "(LOWER(COALESCE(interested_in, '')) LIKE :{$key}"
            . " OR LOWER(COALESCE(comments, '')) LIKE :{$key}"
            . " OR LOWER(COALESCE(lead_source, '')) LIKE :{$key})";
    }

    return ['clause' => ' AND (' . implode(' OR ', $clauses) . ')', 'params' => $params];
}

function getDashboardAnalytics(array $filter): array {
    global $db;

    $where = 'WHERE 1 = 1' . $filter['clause'];
    $params = $filter['params'];

    $sql = "SELECT 
        COUNT(*) AS total_leads,
        SUM(CASE WHEN LOWER(COALESCE(status_color, '')) = 'dark_green' OR LOWER(COALESCE(comments, '')) LIKE '%confirmed%' OR LOWER(COALESCE(comments, '')) LIKE '%deal confirmed%' OR LOWER(COALESCE(comments, '')) LIKE '%happy to proceed%' OR LOWER(COALESCE(comments, '')) LIKE '%quotation sent%' THEN 1 ELSE 0 END) AS closed_won,
        AVG(CASE WHEN email_sent_date IS NOT NULL THEN TIMESTAMPDIFF(HOUR, COALESCE(lead_date, created_at), email_sent_date) END) AS avg_response_hours
        FROM crm_leads {$where}";

    $row = $db->fetchOne($sql, $params) ?: [];
    $total = intval($row['total_leads'] ?? 0);
    $closed = intval($row['closed_won'] ?? 0);
    $avgResponseRaw = $row['avg_response_hours'] ?? null;

    return [
        'total_leads' => $total,
        'closed_won' => $closed,
        'conversion_rate' => $total > 0 ? round(($closed / $total) * 100, 1) : 0.0,
        'avg_response_hours' => $avgResponseRaw !== null ? round(floatval($avgResponseRaw), 1) : null,
    ];
}

function findDashboardPipelineValueField(): ?string {
    global $db;

    $fields = ['deal_value', 'pipeline_value', 'estimated_value', 'lead_value', 'amount', 'budget'];
    $placeholders = implode(', ', array_fill(0, count($fields), '?'));
    $sql = "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS "
        . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'crm_leads' "
        . "AND COLUMN_NAME IN ({$placeholders}) LIMIT 1";

    $row = $db->fetchOne($sql, $fields);
    return $row['COLUMN_NAME'] ?? null;
}

function getDashboardPipelineValue(array $filter): float {
    global $db;

    $field = findDashboardPipelineValueField();
    if (!$field) {
        return 0.0;
    }

    $where = 'WHERE 1 = 1' . $filter['clause'];
    $params = $filter['params'];
    $sql = "SELECT COALESCE(SUM(CASE WHEN LOWER(COALESCE(status_color, '')) <> 'dark_green' AND LOWER(COALESCE(comments, '')) NOT LIKE '%confirmed%' AND LOWER(COALESCE(comments, '')) NOT LIKE '%deal confirmed%' THEN COALESCE({$field}, 0) ELSE 0 END), 0) AS pipeline_value FROM crm_leads {$where}";

    $row = $db->fetchOne($sql, $params) ?: [];
    return floatval($row['pipeline_value'] ?? 0.0);
}

function getDashboardLeadSources(array $filter): array {
    global $db;
    $where = 'WHERE 1 = 1' . $filter['clause'];
    $sql = "SELECT COALESCE(NULLIF(lead_source, ''), 'Unknown') AS source, COUNT(*) AS total FROM crm_leads {$where} GROUP BY source ORDER BY total DESC LIMIT 8";
    return $db->fetchAll($sql, $filter['params']);
}

function getDashboardFunnelCounts(array $filter): array {
    global $db;
    $where = 'WHERE 1 = 1' . $filter['clause'];
    $sql = "SELECT 
        SUM(CASE WHEN LOWER(COALESCE(status_color, '')) = 'dark_green' OR LOWER(COALESCE(comments, '')) LIKE '%confirmed%' OR LOWER(COALESCE(comments, '')) LIKE '%deal confirmed%' OR LOWER(COALESCE(comments, '')) LIKE '%happy to proceed%' OR LOWER(COALESCE(comments, '')) LIKE '%quotation sent%' THEN 1 ELSE 0 END) AS closed_won,
        SUM(CASE WHEN meeting_booked = 1 AND NOT (LOWER(COALESCE(status_color, '')) = 'dark_green' OR LOWER(COALESCE(comments, '')) LIKE '%confirmed%' OR LOWER(COALESCE(comments, '')) LIKE '%deal confirmed%' OR LOWER(COALESCE(comments, '')) LIKE '%happy to proceed%' OR LOWER(COALESCE(comments, '')) LIKE '%quotation sent%') THEN 1 ELSE 0 END) AS meetings_booked,
        SUM(CASE WHEN (email_count > 0 OR call_count > 0 OR whatsapp_count > 0 OR linkedin_count > 0) AND meeting_booked = 0 THEN 1 ELSE 0 END) AS contacted,
        SUM(CASE WHEN LOWER(COALESCE(status_color, '')) <> 'dark_green' AND meeting_booked = 0 AND LOWER(COALESCE(comments, '')) NOT LIKE '%confirmed%' AND LOWER(COALESCE(comments, '')) NOT LIKE '%deal confirmed%' AND LOWER(COALESCE(comments, '')) NOT LIKE '%happy to proceed%' AND LOWER(COALESCE(comments, '')) NOT LIKE '%quotation sent%' THEN 1 ELSE 0 END) AS new_leads
        FROM crm_leads {$where}";

    $row = $db->fetchOne($sql, $filter['params']) ?: [];
    return [
        'New Leads' => intval($row['new_leads'] ?? 0),
        'Contacted' => intval($row['contacted'] ?? 0),
        'Meeting Booked' => intval($row['meetings_booked'] ?? 0),
        'Closed - Won' => intval($row['closed_won'] ?? 0),
    ];
}

function safeJson(array $value): string {
    return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

$dashboardFilter = buildDashboardSegmentFilter($dashboardSegment);
$dashboardAnalytics = getDashboardAnalytics($dashboardFilter);
$dashboardPipelineValue = getDashboardPipelineValue($dashboardFilter);
$dashboardSources = getDashboardLeadSources($dashboardFilter);
$dashboardFunnel = getDashboardFunnelCounts($dashboardFilter);

// ==================== NEW DASHBOARD METRICS FUNCTIONS ====================
/**
 * Get metric counts filtered by role/interested_in field
 */
function normalizeDashboardView(string $view): string {
    $normalized = strtolower(trim($view));
    if ($normalized === 'exhibitors') {
        return 'Exhibitor';
    }
    if ($normalized === 'speakers') {
        return 'Speaker';
    }
    if ($normalized === 'investors' || $normalized === 'pitch investors' || $normalized === 'pitch investor') {
        return 'Pitch Investor';
    }
    if ($normalized === 'sponsors' || $normalized === 'sponsors' || $normalized === 'sponsor') {
        return 'Sponsor';
    }
    if ($normalized === 'partners' || $normalized === 'partners' || $normalized === 'partner') {
        return 'Partner';
    }
    if ($normalized === 'members' || $normalized === 'member') {
        return 'Member';
    }
    return 'all';
}

function buildDashboardViewFilter(string $view, string $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = []): array {
    $role = normalizeDashboardView($view);
    $conditions = [];
    $params = [];

    if ($role !== 'all') {
        $conditions[] = 'LOWER(COALESCE(interested_in, "")) = LOWER(?)';
        $params[] = $role;
    }

    if (!empty($show)) {
        $showKey = normalizeShowKey($show);
        if ($showKey !== '') {
            $conditions[] = 'LOWER(TRIM(COALESCE(show_name, ""))) LIKE ?';
            $params[] = '%' . $showKey . '%';
        } else {
            $conditions[] = 'LOWER(TRIM(COALESCE(show_name, ""))) = LOWER(?)';
            $params[] = $show;
        }
    }

    $assignedTos = array_values(array_filter(array_map('trim', $assignedTos), fn($item) => $item !== ''));
    if (!empty($assignedTos)) {
        $placeholders = implode(', ', array_fill(0, count($assignedTos), '?'));
        $conditions[] = "COALESCE(NULLIF(TRIM(assigned_to), ''), 'Unassigned') IN ({$placeholders})";
        foreach ($assignedTos as $assignedTo) {
            $params[] = $assignedTo;
        }
    }

    $leadSources = array_values(array_filter(array_map('trim', $leadSources), fn($item) => $item !== ''));
    if (!empty($leadSources)) {
        $placeholders = implode(', ', array_fill(0, count($leadSources), '?'));
        $conditions[] = "COALESCE(NULLIF(TRIM(lead_source), ''), 'Unknown') IN ({$placeholders})";
        foreach ($leadSources as $leadSource) {
            $params[] = $leadSource;
        }
    }

    $statuses = array_values(array_filter(array_map('trim', $statuses), fn($item) => $item !== ''));
    if (!empty($statuses)) {
        $statusValues = getStatusFilterValues($statuses);
        if (!empty($statusValues)) {
            $placeholders = implode(', ', array_fill(0, count($statusValues), '?'));
            $conditions[] = "LOWER(TRIM(COALESCE(NULLIF(reply_status, ''), 'Unknown'))) IN ({$placeholders})";
            foreach ($statusValues as $statusValue) {
                $params[] = $statusValue;
            }
        }
    }

    $paymentMethods = array_values(array_filter(array_map('trim', $paymentMethods), fn($item) => $item !== ''));
    if (!empty($paymentMethods)) {
        $placeholders = implode(', ', array_fill(0, count($paymentMethods), '?'));
        $conditions[] = "COALESCE(NULLIF(payment_method, ''), 'Unknown') IN ({$placeholders})";
        foreach ($paymentMethods as $paymentMethod) {
            $params[] = $paymentMethod;
        }
    }

    if (empty($conditions)) {
        return ['clause' => '', 'params' => []];
    }

    $whereClause = ' WHERE ' . implode(' AND ', $conditions);
    return ['clause' => $whereClause, 'params' => $params];
}

function getDashboardMetrics($role = 'all', $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = []) {
    global $db;
    $filter = buildDashboardViewFilter($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);

    $query = "SELECT
        COUNT(*) as total_incoming,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('fresh', 'followup initiated', 'contact initiated', 'discussion in progress') THEN 1 END) as action_required,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('happy to proceed', 'quotation sent') THEN 1 END) as nurturing_intent,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('confirmed', 'deal confirmed') THEN 1 END) as confirmed_bookings,
        COALESCE(SUM(CASE WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('confirmed', 'deal confirmed') THEN COALESCE(amount_incl_vat, 0) ELSE 0 END), 0) as total_revenue
        FROM crm_leads {$filter['clause']}";

    $result = $db->fetchOne($query, $filter['params']);
    $total = intval($result['total_incoming'] ?? 0);
    $confirmed = intval($result['confirmed_bookings'] ?? 0);

    return [
        'total_incoming' => $total,
        'action_required' => intval($result['action_required'] ?? 0),
        'nurturing_intent' => intval($result['nurturing_intent'] ?? 0),
        'confirmed_bookings' => $confirmed,
        'total_revenue' => floatval($result['total_revenue'] ?? 0),
        'conversion_rate' => $total > 0 ? round(($confirmed / $total) * 100, 1) : 0.0
    ];
}

/**
 * Get lead funnel data filtered by role
 */
function getLeadFunnelByRole($role = 'all', $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = []) {
    global $db;
    $filter = buildDashboardViewFilter($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
    $query = "SELECT
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status,''))) IN ('fresh','new','') THEN 1 END) as `Fresh`,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status,''))) IN ('followup initiated','follow-up initiated','followup','follow up initiated') THEN 1 END) as `Followup Initiated`,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status,''))) IN ('discussion in progress','contact initiated','contacted','discussion') THEN 1 END) as `Discussion in Progress`,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status,''))) IN ('quotation sent','happy to proceed') THEN 1 END) as `Quotation Sent`,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status,''))) IN ('deal confirmed','confirmed') THEN 1 END) as `Deal Confirmed`,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status,''))) IN ('not interested','not available') THEN 1 END) as `Not Interested`,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status,''))) IN ('duplicate entry','duplicate') THEN 1 END) as `Duplicate Entry`
        FROM crm_leads {$filter['clause']}";

    $result = $db->fetchOne($query, $filter['params']);
    return [
        'Fresh'                  => intval($result['Fresh'] ?? 0),
        'Followup Initiated'     => intval($result['Followup Initiated'] ?? 0),
        'Discussion in Progress' => intval($result['Discussion in Progress'] ?? 0),
        'Quotation Sent'         => intval($result['Quotation Sent'] ?? 0),
        'Deal Confirmed'         => intval($result['Deal Confirmed'] ?? 0),
        'Not Interested'         => intval($result['Not Interested'] ?? 0),
        'Duplicate Entry'        => intval($result['Duplicate Entry'] ?? 0),
    ];
}

/**
 * Get lead sources distribution filtered by role
 */
function getLeadSourcesByRole($role = 'all', $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = []) {
    global $db;
    $filter = buildDashboardViewFilter($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
    $query = "SELECT 
        COALESCE(NULLIF(lead_source, ''), 'Unknown') as source,
        COUNT(*) as total
        FROM crm_leads {$filter['clause']}
        GROUP BY source
        ORDER BY total DESC
        LIMIT 8";
    
    return $db->fetchAll($query, $filter['params']);
}

function getDashboardRevenueField(): string {
    global $db;
    $fields = ['deal_value', 'pipeline_value', 'estimated_value', 'lead_value', 'amount', 'budget'];
    $placeholders = implode(', ', array_fill(0, count($fields), '?'));
    $fieldCheckSql = "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS "
        . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'crm_leads' "
        . "AND COLUMN_NAME IN ({$placeholders}) LIMIT 1";
    $fieldRow = $db->fetchOne($fieldCheckSql, $fields);
    return $fieldRow['COLUMN_NAME'] ?? 'deal_value';
}

function getRevenueBySource($role = 'all', $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = [], string $groupBy = 'payment_method') {
    global $db;
    $groupMap = [
        'assignedTo' => 'assigned_to',
        'leadSource' => 'lead_source',
        'status' => 'reply_status',
        'paymentMethod' => 'payment_method',
        'assigned_to' => 'assigned_to',
        'lead_source' => 'lead_source',
        'reply_status' => 'reply_status',
        'payment_method' => 'payment_method'
    ];
    $groupField = $groupMap[$groupBy] ?? 'payment_method';

    $filter = buildDashboardViewFilter($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
    $query = "SELECT 
        COALESCE(NULLIF({$groupField}, ''), 'Unknown') as source,
        COALESCE(SUM(COALESCE(amount_incl_vat, 0)), 0) as revenue
        FROM crm_leads {$filter['clause']}
        GROUP BY source
        ORDER BY revenue DESC
        LIMIT 8";
    return $db->fetchAll($query, $filter['params']);
}

function getStatusDistributionByRole($role = 'all', $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = []) {
    global $db;
    $filter = buildDashboardViewFilter($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
    $query = "SELECT status, SUM(total) as total FROM (
            SELECT CASE
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('fresh') THEN 'fresh'
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('followup initiated', 'follow-up initiated', 'followup', 'follow up initiated') THEN 'followup initiated'
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('discussion in progress', 'discussion', 'contact initiated', 'contacted') THEN 'discussion in progress'
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('quotation sent', 'quotation', 'quoted', 'happy to proceed') THEN 'quotation sent'
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('deal confirmed', 'confirmed') THEN 'deal confirmed'
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('not interested') THEN 'not interested'
                WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('duplicate entry', 'duplicate') THEN 'duplicate entry'
                ELSE NULL
            END as status,
            1 as total
            FROM crm_leads {$filter['clause']}
        ) status_map
        WHERE status IS NOT NULL
        GROUP BY status";
    $rows = $db->fetchAll($query, $filter['params']);
    $colors = [
        'fresh' => '#a5b4fc',
        'followup initiated' => '#d1d5db',
        'discussion in progress' => '#fff2cc',
        'quotation sent' => '#d9ead3',
        'deal confirmed' => '#16a34a',
        'not interested' => '#b91c1c',
        'duplicate entry' => '#4b5563'
    ];

    $statusOrder = ['fresh', 'followup initiated', 'discussion in progress', 'quotation sent', 'deal confirmed', 'not interested', 'duplicate entry'];
    $aggregated = [];
    foreach ($rows as $row) {
        $key = trim($row['status'] ?? '');
        if ($key === '') {
            continue;
        }
        $aggregated[$key] = ($aggregated[$key] ?? 0) + intval($row['total'] ?? 0);
    }

    $result = [];
    foreach ($statusOrder as $statusLabel) {
        if (empty($aggregated[$statusLabel])) {
            continue;
        }
        $result[] = [
            'status' => $statusLabel,
            'total' => $aggregated[$statusLabel],
            'color' => $colors[$statusLabel] ?? '#64748b'
        ];
    }
    return $result;
}

function getActivityBottleneckByRole($role = 'all', $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = []) {
    global $db;
    $filter = buildDashboardViewFilter($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
    $query = "SELECT 
        COALESCE(NULLIF(assigned_to, ''), 'Unassigned') as rep,
        COUNT(CASE WHEN reply_status IN ('contact initiated', 'discussion in progress') THEN 1 END) as contact_initiated,
        COUNT(CASE WHEN reply_status IN ('happy to proceed', 'quotation sent') THEN 1 END) as happy_to_proceed
        FROM crm_leads {$filter['clause']}
        GROUP BY rep
        ORDER BY contact_initiated DESC, happy_to_proceed DESC
        LIMIT 8";
    return $db->fetchAll($query, $filter['params']);
}

function getActivityOutcomeByRole($role = 'all', $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = []) {
    global $db;
    $filter = buildDashboardViewFilter($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
    $query = "SELECT 
        COALESCE(NULLIF(assigned_to, ''), 'Unassigned') as rep,
        COALESCE(SUM(call_count), 0) as call_count,
        COALESCE(SUM(email_count), 0) as email_count,
        COALESCE(SUM(whatsapp_count), 0) as whatsapp_count,
        COUNT(CASE WHEN LOWER(TRIM(COALESCE(reply_status, ''))) IN ('confirmed', 'deal confirmed') THEN 1 END) as confirmed
        FROM crm_leads {$filter['clause']}
        GROUP BY rep
        ORDER BY call_count DESC, email_count DESC, whatsapp_count DESC
        LIMIT 8";
    return $db->fetchAll($query, $filter['params']);
}

function getShowMetadataMap() {
    return [
        'bournemouth' => [
            'id' => 'bournemouth',
            'name' => 'Bournemouth',
            'display' => 'Bournemouth Expo',
            'date' => '25 June 2026',
            'start_date' => '2026-06-25',
            'venue' => 'Citygate Centre, Bournemouth BH8 8AS',
            'link' => 'https://b2bgrowthexpo.com/bournemouth-expo/'
        ],
        'mumbai' => [
            'id' => 'mumbai',
            'name' => 'Mumbai',
            'display' => 'Mumbai Expo',
            'date' => '12-13 Oct 2026',
            'start_date' => '2026-10-12',
            'venue' => 'Bombay Exhibition Centre, Mumbai, Maharashtra 400063, India',
            'link' => 'https://b2bgrowthexpo.com/mumbai-expo/'
        ],
        'cardiff' => [
            'id' => 'cardiff',
            'name' => 'Cardiff',
            'display' => 'Cardiff Expo',
            'date' => '29 October 2026',
            'start_date' => '2026-10-29',
            'venue' => 'Cardiff City Stadium, Cardiff CF11 8AZ',
            'link' => 'https://b2bgrowthexpo.com/cardiff-expo/'
        ],
        'edinburgh' => [
            'id' => 'edinburgh',
            'name' => 'Edinburgh',
            'display' => 'Edinburgh Expo',
            'date' => '24 September 2026',
            'start_date' => '2026-09-24',
            'venue' => 'Crieff Hydro Hotel, PH7 3LQ, UK',
            'link' => 'https://b2bgrowthexpo.com/edinburgh-expo/'
        ],
        'birmingham' => [
            'id' => 'birmingham',
            'name' => 'Birmingham',
            'display' => 'Birmingham Expo',
            'date' => '26-27 Nov 2026',
            'start_date' => '2026-11-26',
            'venue' => 'National Conference Centre, Birmingham B92 0EJ',
            'link' => 'https://b2bgrowthexpo.com/birmingham-expo/'
        ],
        'dubai' => [
            'id' => 'dubai',
            'name' => 'Dubai',
            'display' => 'Dubai Expo',
            'date' => '09-10 Dec 2026',
            'start_date' => '2026-12-09',
            'venue' => 'Millennium Airport Hotel Dubai, United Arab Emirates',
            'link' => 'https://b2bgrowthexpo.com/dubai-expo/'
        ],
        'southampton' => [
            'id' => 'southampton',
            'name' => 'Southampton',
            'display' => 'Southampton Expo',
            'date' => '28 January 2027',
            'start_date' => '2027-01-28',
            'venue' => 'Hilton at the Utilita Bowl, Southampton',
            'link' => 'https://b2bgrowthexpo.com/southampton-expo/'
        ],
        'london' => [
            'id' => 'london',
            'name' => 'London',
            'display' => 'London Expo',
            'date' => '23-24 Feb 2027',
            'start_date' => '2027-02-23',
            'venue' => 'London Olympia, United Kingdom',
            'link' => 'https://b2bgrowthexpo.com/london-expo/'
        ],
        'milton keynes' => [
            'id' => 'milton keynes',
            'name' => 'Milton Keynes',
            'display' => 'Milton Keynes Expo',
            'date' => '29 April 2027',
            'start_date' => '2027-04-29',
            'venue' => 'The Ridgeway Center, MK12 5TH',
            'link' => 'https://b2bgrowthexpo.com/milton-keynes-expo/'
        ],
        'portsmouth' => [
            'id' => 'portsmouth',
            'name' => 'Portsmouth',
            'display' => 'Portsmouth Expo',
            'date' => '14 May 2026',
            'start_date' => '2026-05-14',
            'venue' => 'John Pounds Centre, Portsmouth PO1 3HN',
            'link' => 'https://b2bgrowthexpo.com/portsmouth-expo/'
        ],
        'basingstoke' => [
            'id' => 'basingstoke',
            'name' => 'Basingstoke',
            'display' => 'Basingstoke Expo',
            'date' => '18 June 2026',
            'start_date' => '2026-06-18',
            'venue' => 'The Apollo Hotel, Basingstoke RG24 9NU',
            'link' => 'https://b2bgrowthexpo.com/basingstoke-expo/'
        ],
        'isle of man' => [
            'id' => 'isle of man',
            'name' => 'Isle of Man',
            'display' => 'Isle of Man Expo',
            'date' => 'TBD',
            'start_date' => null,
            'venue' => 'TBD',
            'link' => 'https://b2bgrowthexpo.com/isle-of-man-expo/'
        ],
    ];
}

function getShowTitleColorMap() {
    return [
        'bournemouth' => '#0d6efd',
        'mumbai' => '#d946ef',
        'cardiff' => '#ec4899',
        'edinburgh' => '#14b8a6',
        'birmingham' => '#f97316',
        'dubai' => '#0ea5e9',
        'southampton' => '#10b981',
        'london' => '#f43f5e',
        'milton keynes' => '#8b5cf6',
        'portsmouth' => '#22c55e',
        'basingstoke' => '#6366f1',
        'isle of man' => '#f59e0b'
    ];
}

function getShowTitleColor($showName) {
    $key = normalizeShowKey($showName);
    $colors = getShowTitleColorMap();
    return $colors[$key] ?? '#111827';
}

function getOrderedShowKeys() {
    return [
        'bournemouth',
        'mumbai',
        'cardiff',
        'edinburgh',
        'birmingham',
        'dubai',
        'southampton',
        'london',
        'milton keynes',
        'portsmouth',
        'basingstoke',
        'isle of man'
    ];
}

function getOrderedShowList() {
    $shows = [];
    $map = getShowMetadataMap();
    foreach (getOrderedShowKeys() as $key) {
        if (isset($map[$key])) {
            $shows[] = $map[$key];
        }
    }
    return $shows;
}

function normalizeShowKey($showName) {
    $normalized = strtolower(trim($showName));
    if ($normalized === '') {
        return '';
    }
    foreach (getShowMetadataMap() as $key => $meta) {
        if (strpos($normalized, $key) !== false) {
            return $key;
        }
        if (!empty($meta['name']) && strpos(strtolower($meta['name']), $normalized) !== false) {
            return $key;
        }
        if (!empty($meta['display']) && strpos(strtolower($meta['display']), $normalized) !== false) {
            return $key;
        }
    }
    return '';
}

function findShowMetadata($showName) {
    $key = normalizeShowKey($showName);
    $showMeta = getShowMetadataMap();
    if ($key !== '' && isset($showMeta[$key])) {
        return $showMeta[$key];
    }
    return ['id' => $showName, 'name' => $showName, 'display' => $showName, 'date' => 'TBD', 'venue' => '', 'link' => ''];
}

function getShowMetricsForRole($role = 'all') {
    global $db;
    $filter = buildDashboardViewFilter($role, '');
    $extraWhere = trim($filter['clause']) ? ' AND TRIM(COALESCE(show_name, "")) != ""' : ' WHERE TRIM(COALESCE(show_name, "")) != ""';
    $query = "SELECT TRIM(show_name) as show_name,
        COUNT(CASE WHEN reply_status = 'fresh' THEN 1 END) as fresh,
        COUNT(CASE WHEN reply_status IN ('contact initiated', 'discussion in progress') THEN 1 END) as contact_initiated,
        COUNT(CASE WHEN reply_status IN ('happy to proceed', 'quotation sent') THEN 1 END) as happy_to_proceed,
        COUNT(CASE WHEN reply_status IN ('confirmed', 'deal confirmed') THEN 1 END) as confirmed
        FROM crm_leads {$filter['clause']} {$extraWhere}
        GROUP BY TRIM(show_name)
        ORDER BY show_name ASC";

    $rows = $db->fetchAll($query, $filter['params']);
    $result = [];
    foreach ($rows as $row) {
        $showName = trim($row['show_name'] ?? '');
        if ($showName === '') {
            continue;
        }
        $result[$showName] = [
            'fresh' => intval($row['fresh'] ?? 0),
            'contact_initiated' => intval($row['contact_initiated'] ?? 0),
            'happy_to_proceed' => intval($row['happy_to_proceed'] ?? 0),
            'confirmed' => intval($row['confirmed'] ?? 0)
        ];
    }
    return $result;
}

/**
 * Build the search filter for dashboard leads based on existing crm_leads columns.
 */
/**
 * Find the best matching column for a given search value
 * Returns the column name with the highest match count
 */
function findBestMatchingColumn($value) {
    global $db;
    
    $value_lower = strtolower(trim($value));
    $value_partial = '%' . $value_lower . '%';
    
    // Columns to check, ordered by priority
    $searchFields = [
        'assigned_to',
        'reply_status',
        'show_name',
        'lead_source',
        'payment_method',
        'next_followup',
        'first_name',
        'last_name',
        'email',
        'company_name',
        'designation',
        'interested_in',
        'comments',
        'personal_linkedin',
        'company_website',
        'stand_size',
        'payment_status'
    ];
    
    $tableColumns = $db->getTableColumns('crm_leads');
    $bestMatch = null;
    $maxCount = 0;
    
    foreach ($searchFields as $field) {
        if (!in_array($field, $tableColumns, true)) {
            continue;
        }
        
        // Use COLLATE utf8mb4_general_ci for case-insensitive matching
        $query = "SELECT COUNT(*) as cnt FROM crm_leads WHERE LOWER(`{$field}`) LIKE ?";
        $result = $db->fetchOne($query, [$value_partial]);
        $count = intval($result['cnt'] ?? 0);
        
        // If this column has more matches, it's a better fit
        if ($count > $maxCount) {
            $maxCount = $count;
            $bestMatch = $field;
        }
    }
    
    return $bestMatch;
}

/**
 * Build smart search filter from comma-separated values
 * Each value is matched to its best-fitting column with AND logic
 */
function buildSmartSearchFilter($search, &$params) {
    global $db;
    
    if (empty($search)) {
        return '';
    }
    
    // Parse comma-separated values
    $searchValues = array_map('trim', explode(',', $search));
    $searchValues = array_filter($searchValues, fn($v) => !empty($v));
    
    if (empty($searchValues)) {
        return '';
    }
    
    // We'll match each token across a set of searchable columns (OR per token)
    // then combine tokens with AND so all tokens must match (in any column).
    $tableColumns = $db->getTableColumns('crm_leads');
    $searchFields = [
        'assigned_to', 'lead_date', 'lead_source', 'lead_name', 'full_name', 'name',
        'first_name', 'last_name', 'company_name', 'mobile', 'designation', 'email',
        'interested_in', 'show_name', 'next_followup', 'reply_status', 'comments',
        'company_website', 'personal_linkedin', 'company_linkedin', 'stand_size',
        'payment_method', 'payment_status', 'sumup_custom_link', 'sumup_link',
        'email_count', 'call_count', 'whatsapp_count', 'amount'
    ];

    // Filter to only existing columns
    $searchFields = array_values(array_filter($searchFields, fn($c) => in_array($c, $tableColumns, true)));
    if (empty($searchFields)) {
        return '';
    }

    $numericColumns = ['email_count', 'call_count', 'whatsapp_count', 'amount'];
    $tokenConditions = [];

    foreach ($searchValues as $value) {
        $subConds = [];
        $lowerVal = '%' . strtolower($value) . '%';
        foreach ($searchFields as $field) {
            if (in_array($field, $numericColumns, true)) {
                $subConds[] = "CAST(`{$field}` AS CHAR) LIKE ?";
                $params[] = $value . '%';
            } else {
                $subConds[] = "LOWER(`{$field}`) LIKE ?";
                $params[] = $lowerVal;
            }
        }

        if (!empty($subConds)) {
            $tokenConditions[] = '(' . implode(' OR ', $subConds) . ')';
        }
    }

    if (empty($tokenConditions)) {
        return '';
    }

    // Combine tokens with AND: each token must match in any of the searchable columns
    return implode(' AND ', $tokenConditions);
}

/**
 * Legacy search filter function - kept for backwards compatibility
 */
function buildDashboardLeadsSearchFilter($search, &$params) {
    global $db;
    $searchTerm = '%' . $search . '%';
    $searchFields = [
        'assigned_to',
        'lead_date',
        'lead_source',
        'lead_name',
        'full_name',
        'name',
        'first_name',
        'last_name',
        'company_name',
        'mobile',
        'designation',
        'email',
        'interested_in',
        'show_name',
        'next_followup',
        'reply_status',
        'comments',
        'company_website',
        'personal_linkedin',
        'company_linkedin',
        'stand_size',
        'payment_method',
        'payment_status',
        'sumup_custom_link',
        'sumup_link',
        'email_count',
        'call_count',
        'whatsapp_count',
        'amount'
    ];
    $tableColumns = $db->getTableColumns('crm_leads');
    $numericColumns = ['email_count', 'call_count', 'whatsapp_count', 'amount'];
    $conditions = [];

    foreach ($searchFields as $field) {
        if (!in_array($field, $tableColumns, true)) {
            continue;
        }

        if (in_array($field, $numericColumns, true)) {
            $conditions[] = "CAST(`{$field}` AS CHAR) LIKE ?";
        } else {
            $conditions[] = "`{$field}` LIKE ?";
        }

        $params[] = $searchTerm;
    }

    if (empty($conditions)) {
        return '';
    }

    return '(' . implode(' OR ', $conditions) . ')';
}

/**
 * Get paginated leads filtered by role, search, and status
 */
function getDashboardLeadsFiltered($role = 'all', $search = '', $status = '', $page = 1, $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = [], $followupStart = '', $followupEnd = '', $perPage = 5) {
    global $db;
    $filter = buildDashboardViewFilter($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
    $whereConditions = [];
    $params = $filter['params'];
    
    // Smart search filter - parse comma-separated values with AND logic
    if (!empty($search)) {
        $searchCondition = buildSmartSearchFilter($search, $params);
        if ($searchCondition !== '') {
            $whereConditions[] = $searchCondition;
        }
    }
    
    // Status filter
    if (!empty($status)) {
        $statusValues = getStatusFilterValues([$status]);
        if (!empty($statusValues)) {
            $placeholders = implode(', ', array_fill(0, count($statusValues), '?'));
            $whereConditions[] = "LOWER(TRIM(COALESCE(reply_status, ''))) IN ({$placeholders})";
            foreach ($statusValues as $statusValue) {
                $params[] = $statusValue;
            }
        }
    }

    // Next follow-up date range filter
    if (!empty($followupStart)) {
        $whereConditions[] = 'next_followup >= ?';
        $params[] = $followupStart;
    }
    if (!empty($followupEnd)) {
        $whereConditions[] = 'next_followup <= ?';
        $params[] = $followupEnd;
    }
    
    $whereClause = '';
    if (!empty($whereConditions)) {
        $whereClause = ($filter['clause'] === '' ? ' WHERE ' : ' AND ') . implode(' AND ', $whereConditions);
    }
    
    $limit = $perPage;
    $offset = ($page - 1) * $limit;
    $showSortExpr = buildShowSortExpression();

    $query = "SELECT *,
            {$showSortExpr} AS show_sort
        FROM crm_leads {$filter['clause']}{$whereClause}
        ORDER BY show_sort ASC,
            COALESCE(next_followup, '9999-12-31') ASC,
            CASE LOWER(TRIM(COALESCE(reply_status, '')))
                WHEN 'fresh' THEN 1
                WHEN 'followup initiated' THEN 2
                WHEN 'quotation sent' THEN 3
                WHEN 'discussion in progress' THEN 4
                WHEN 'deal confirmed' THEN 5
                WHEN 'not interested' THEN 6
                WHEN 'duplicate entry' THEN 7
                ELSE 8
            END,
            COALESCE(created_at, lead_date, lead_id) DESC
        LIMIT ? OFFSET ?";
    $params[] = $limit;
    $params[] = $offset;
    
    return $db->fetchAll($query, $params);
}

/**
 * Get total count of filtered leads for pagination
 */
function getDashboardLeadsCount($role = 'all', $search = '', $status = '', $show = '', array $assignedTos = [], array $leadSources = [], array $statuses = [], array $paymentMethods = [], $followupStart = '', $followupEnd = '') {
    global $db;
    $filter = buildDashboardViewFilter($role, $show, $assignedTos, $leadSources, $statuses, $paymentMethods);
    $whereConditions = [];
    $params = $filter['params'];
    
    // Smart search filter - parse comma-separated values with AND logic
    if (!empty($search)) {
        $searchCondition = buildSmartSearchFilter($search, $params);
        if ($searchCondition !== '') {
            $whereConditions[] = $searchCondition;
        }
    }
    
    // Status filter
    if (!empty($status)) {
        $statusValues = getStatusFilterValues([$status]);
        if (!empty($statusValues)) {
            $placeholders = implode(', ', array_fill(0, count($statusValues), '?'));
            $whereConditions[] = "LOWER(TRIM(COALESCE(reply_status, ''))) IN ({$placeholders})";
            foreach ($statusValues as $statusValue) {
                $params[] = $statusValue;
            }
        }
    }

    // Next follow-up date range filter
    if (!empty($followupStart)) {
        $whereConditions[] = 'next_followup >= ?';
        $params[] = $followupStart;
    }
    if (!empty($followupEnd)) {
        $whereConditions[] = 'next_followup <= ?';
        $params[] = $followupEnd;
    }
    
    $whereClause = '';
    if (!empty($whereConditions)) {
        $whereClause = ($filter['clause'] === '' ? ' WHERE ' : ' AND ') . implode(' AND ', $whereConditions);
    }
    $query = "SELECT COUNT(*) as total FROM crm_leads {$filter['clause']}{$whereClause}";
    
    $result = $db->fetchOne($query, $params);
    return intval($result['total'] ?? 0);
}

/**
 * Get distinct reply statuses for filter dropdown
 */
function getReplyStatuses() {
    // Return only canonical statuses for the filter dropdown
    $standardStatuses = getCanonicalStatuses();
    
    // Convert to the format expected by the dropdown
    $result = [];
    foreach ($standardStatuses as $status) {
        $result[] = ['reply_status' => $status];
    }
    return $result;
}

function getCanonicalStatuses(): array {
    return ['fresh', 'followup initiated', 'discussion in progress', 'quotation sent', 'deal confirmed', 'not interested', 'duplicate entry'];
}

function getCanonicalStatusAliases(): array {
    return [
        'fresh' => ['fresh'],
        'followup initiated' => ['followup initiated', 'follow-up initiated'],
        'discussion in progress' => ['discussion in progress', 'contact initiated', 'contacted', 'discussion'],
        'quotation sent' => ['quotation sent', 'happy to proceed', 'quotation', 'quoted'],
        'deal confirmed' => ['deal confirmed', 'confirmed'],
        'not interested' => ['not interested'],
        'duplicate entry' => ['duplicate entry', 'duplicate']
    ];
}

function normalizeReplyStatus(string $status): string {
    $statusKey = strtolower(trim($status));
    $aliases = getCanonicalStatusAliases();
    foreach ($aliases as $canonical => $variants) {
        if (in_array($statusKey, $variants, true)) {
            return $canonical;
        }
    }
    return $statusKey;
}

function getStatusFilterValues(array $statuses): array {
    $result = [];
    $aliases = getCanonicalStatusAliases();
    foreach ($statuses as $status) {
        $statusKey = normalizeReplyStatus($status);
        if (isset($aliases[$statusKey])) {
            foreach ($aliases[$statusKey] as $mappedStatus) {
                $result[] = $mappedStatus;
            }
        }
    }
    return array_values(array_unique(array_filter(array_map('trim', $result), fn($item) => $item !== '')));
}

/**
 * Get distinct shows for filter dropdown
 */
function getDistinctShows() {
    global $db;
    $query = "SELECT DISTINCT TRIM(show_name) as show_name FROM crm_leads WHERE show_name IS NOT NULL AND show_name != '' ORDER BY show_name ASC";
    $shows = $db->fetchAll($query);
    $result = [];
    foreach ($shows as $show) {
        if (!empty($show['show_name'])) {
            $result[] = ['show_name' => $show['show_name']];
        }
    }
    return $result;
}

function getDistinctAssignedToOptions() {
    global $db;
    $rows = $db->fetchAll("SELECT DISTINCT TRIM(COALESCE(assigned_to, '')) as assigned_to FROM crm_leads WHERE assigned_to IS NOT NULL AND TRIM(assigned_to) != '' ORDER BY assigned_to ASC");
    $result = array_values(array_filter(array_map(fn($row) => $row['assigned_to'] ?? '', $rows), fn($value) => $value !== ''));
    if (!in_array('Unassigned', $result, true)) {
        array_unshift($result, 'Unassigned');
    }
    return $result;
}

function getDistinctLeadSourceOptions() {
    global $db;
    $rows = $db->fetchAll("SELECT DISTINCT TRIM(COALESCE(lead_source, '')) as lead_source FROM crm_leads WHERE lead_source IS NOT NULL AND TRIM(lead_source) != '' ORDER BY lead_source ASC");
    return array_values(array_filter(array_map(fn($row) => $row['lead_source'] ?? '', $rows), fn($value) => $value !== ''));
}

function getDistinctPaymentMethods() {
    global $db;
    $rows = $db->fetchAll("SELECT DISTINCT TRIM(COALESCE(payment_method, '')) as payment_method FROM crm_leads WHERE payment_method IS NOT NULL AND TRIM(payment_method) != '' ORDER BY payment_method ASC");
    return array_values(array_filter(array_map(fn($row) => $row['payment_method'] ?? '', $rows), fn($value) => $value !== ''));
}

// Initial data for dashboard
$dashboardView = $_GET['view'] ?? ($_GET['dashboard_role'] ?? 'all');
$selectedRole = normalizeDashboardView($dashboardView);
$dashboardMetrics = getDashboardMetrics($selectedRole);
$leadFunnelByRole = getLeadFunnelByRole($selectedRole);
$leadSourcesByRole = getLeadSourcesByRole($selectedRole);
$replyStatuses = getReplyStatuses();
$distinctShows = getDistinctShows();
$distinctAssignedTos = getDistinctAssignedToOptions();
$distinctLeadSources = getDistinctLeadSourceOptions();
$distinctPaymentMethods = getDistinctPaymentMethods();
$distinctStatuses = getCanonicalStatuses();
$_sigRow = !empty($_SESSION['email']) ? $db->fetchOne("SELECT email_signature FROM crm_users WHERE LOWER(email) = LOWER(?)", [$_SESSION['email']]) : [];
$emailSignature = $_sigRow['email_signature'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="crm-user-name" content="<?= htmlspecialchars($nav_display_name, ENT_QUOTES) ?>">
    <meta name="crm-user-role" content="<?= htmlspecialchars($user_role ?? '', ENT_QUOTES) ?>"><?php // used by assigned_to confirmation dialog ?>
    <script>window.emailSignature = <?= json_encode($emailSignature) ?>;</script>
    <title>Staff Dashboard - B2B Growth Expo CRM</title>
    <script src="https://accounts.google.com/gsi/client" async defer></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        .dashboard-segment-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            margin-bottom: 18px;
        }
        .segment-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.65rem 1rem;
            border-radius: 999px;
            border: 1px solid rgba(33, 37, 41, 0.12);
            color: #212529;
            text-decoration: none;
            font-weight: 600;
            background: #fff;
            transition: background 0.2s ease, color 0.2s ease, transform 0.2s ease;
        }
        .segment-pill.active,
        .segment-pill:hover {
            background: #0d6efd;
            color: #fff;
            border-color: transparent;
            transform: translateY(-1px);
        }
        .dashboard-chart-card {
            min-height: 340px;
            padding: 18px;
        }
        .dashboard-chart-card h3 {
            margin-bottom: 1rem;
            font-size: 1.05rem;
        }
        /* AI search response bubble: constrain height and enable scrolling for large outputs */
        .ai-search-response {
            display: block;
            position: relative;
            max-height: 36vh;
            overflow-y: auto;
            background: #fff;
            border: 1px solid rgba(0,0,0,0.08);
            padding: 12px;
            border-radius: 8px;
            box-shadow: 0 6px 18px rgba(0,0,0,0.06);
            margin-top: 8px;
            white-space: pre-wrap;
            word-wrap: break-word;
            -webkit-overflow-scrolling: touch;
        }
        .ai-search-response.hidden { display: none; }
        .ai-response-body { font-size: 14px; line-height: 1.5; color: #111; }
    </style>
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f8f9fa;
            color: #333;
        }

        .navbar {
            position: sticky;
            top: 0;
            left: 0;
            right: 0;
            width: 100%;
            z-index: 9999;
            background: linear-gradient(rgba(0, 0, 0, 0.4), rgba(0, 0, 0, 0.4)),
                url('Images/B2B_1.png') center/cover no-repeat;
            background-size: cover;
            color: white;
            padding: 6px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            min-height: 52px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
            gap: 14px;
        }

        .navbar-left {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        /* ── Notification Bell ─────────────────────────────────── */
        .notif-bell-wrap {
            position: relative;
            display: inline-flex;
            align-items: center;
        }
        .notif-bell-btn {
            background: none;
            border: none;
            border-radius: 0;
            width: auto;
            height: auto;
            padding: 4px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            font-size: 17px;
            color: #fff;
            transition: opacity 0.15s;
            position: relative;
        }
        .notif-bell-btn:hover { opacity: 0.75; }
        .notif-badge {
            position: absolute;
            top: -4px;
            right: -4px;
            background: #ef4444;
            color: #fff;
            font-size: 10px;
            font-weight: 700;
            min-width: 17px;
            height: 17px;
            border-radius: 99px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 3px;
            border: 2px solid transparent;
            line-height: 1;
        }
        .notif-badge[data-count="0"] { display: none; }
        .notif-panel {
            position: absolute;
            top: calc(100% + 10px);
            right: 0;
            width: 340px;
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            box-shadow: 0 12px 32px rgba(15,23,42,0.14);
            z-index: 8500;
            display: none;
            overflow: hidden;
        }
        .notif-panel.open { display: block; }
        .notif-panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 16px 10px;
            border-bottom: 1px solid #f1f5f9;
            font-weight: 600;
            font-size: 13px;
            color: #1e293b;
        }
        .notif-header-actions { display: flex; align-items: center; gap: 2px; }
        .notif-action-btn {
            font-size: 10.5px;
            color: #6366f1;
            background: none;
            border: none;
            cursor: pointer;
            padding: 2px 6px;
            border-radius: 4px;
            white-space: nowrap;
        }
        .notif-action-btn:hover { background: #eef2ff; }
        .notif-action-danger { color: #ef4444; }
        .notif-action-danger:hover { background: #fef2f2; color: #dc2626; }
        /* keep old class name working for any external references */
        .notif-mark-all-btn { font-size: 11px; color: #6366f1; background: none; border: none; cursor: pointer; padding: 2px 6px; border-radius: 4px; }
        .notif-mark-all-btn:hover { background: #eef2ff; }
        .notif-list {
            max-height: 360px;
            overflow-y: auto;
        }
        .notif-empty {
            padding: 28px 16px;
            text-align: center;
            font-size: 12px;
            color: #9ca3af;
        }
        .notif-item {
            display: flex; align-items: flex-start; gap: 8px;
            padding: 11px 16px;
            border-bottom: 1px solid #f8fafc;
            transition: background 0.1s;
        }
        .notif-item:hover { background: #f8fafc; }
        .notif-item.unread { background: #eef2ff; }
        .notif-item.unread:hover { background: #e0e7ff; }
        .notif-cb {
            flex-shrink: 0; margin-top: 3px; cursor: pointer;
            accent-color: #6366f1; width: 13px; height: 13px;
        }
        .notif-item-content { flex: 1; min-width: 0; cursor: pointer; }
        .notif-item-title {
            font-size: 12.5px;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 2px;
        }
        .notif-item-body {
            font-size: 11.5px;
            color: #64748b;
            line-height: 1.4;
        }
        .notif-item-time {
            font-size: 10.5px;
            color: #94a3b8;
            margin-top: 4px;
        }
        .notif-request-actions {
            display: flex;
            gap: 6px;
            margin-top: 8px;
        }
        .notif-approve-btn, .notif-deny-btn {
            flex: 1;
            padding: 5px 0;
            font-size: 11.5px;
            font-weight: 500;
            border-radius: 6px;
            cursor: pointer;
            border: 1px solid;
            transition: all 0.15s;
        }
        .notif-approve-btn { background: #f0fdf4; color: #16a34a; border-color: #bbf7d0; }
        .notif-approve-btn:hover { background: #dcfce7; }
        .notif-deny-btn { background: #fef2f2; color: #dc2626; border-color: #fecaca; }
        .notif-deny-btn:hover { background: #fee2e2; }

        /* ── Account Settings — Mail section ──────────────────── */
        .mail-settings-section { margin-top: 4px; }
        .mail-settings-tabs {
            display: flex;
            gap: 6px;
            margin-bottom: 14px;
        }
        .mail-tab-btn {
            flex: 1;
            padding: 7px 0;
            font-size: 12px;
            font-weight: 500;
            border-radius: 7px;
            border: 1px solid #e2e8f0;
            background: #f8fafc;
            color: #64748b;
            cursor: pointer;
            transition: all 0.15s;
        }
        .mail-tab-btn.active {
            background: #6366f1;
            color: #fff;
            border-color: #6366f1;
        }
        .mail-tab-pane { display: none; }
        .mail-tab-pane.active { display: block; }

        .brand-row {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .brand-logo-wrapper {
            position: relative;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 22px;
            padding: 8px;
            min-width: 64px;
            min-height: 64px;
            background: rgba(255,255,255,0.12);
            box-shadow: inset 0 0 0 1px rgba(255,255,255,0.18), 0 12px 28px rgba(15, 23, 42, 0.16);
            overflow: visible;
            perspective: 320px;
            transform-style: preserve-3d;
        }

        .brand-logo-wrapper::before {
            content: '';
            position: absolute;
            inset: -8px;
            border-radius: 26px;
            background: radial-gradient(circle at 30% 30%, rgba(56,189,248,0.22), transparent 28%),
                        radial-gradient(circle at 70% 70%, rgba(59,130,246,0.16), transparent 25%);
            filter: blur(16px);
            pointer-events: none;
            z-index: 0;
        }

        .brand-logo-page {
            position: absolute;
            width: 36px;
            height: 44px;
            border-radius: 5px;
            background: rgba(255,255,255,0.96);
            border: 1px solid rgba(148,163,184,0.22);
            box-shadow: 0 14px 26px rgba(15,23,42,0.1);
            transform-origin: bottom center;
            transform-style: preserve-3d;
            backface-visibility: hidden;
            opacity: 0.95;
            z-index: 1;
        }

        .brand-logo-page.page-1 { top: 8px; left: 8px; animation: pageFlip1 3.2s ease-in-out infinite; }
        .brand-logo-page.page-2 { top: 6px; left: 14px; animation: pageFlip2 3.2s ease-in-out infinite 0.2s; }
        .brand-logo-page.page-3 { top: 4px; left: 20px; animation: pageFlip3 3.2s ease-in-out infinite 0.4s; }
        .brand-logo-page.page-4 { top: 2px; left: 26px; animation: pageFlip4 3.2s ease-in-out infinite 0.6s; }

        .brand-logo-overlay {
            position: absolute;
            inset: 0;
            border-radius: 22px;
            background: linear-gradient(180deg, rgba(255,255,255,0.16), transparent 55%);
            pointer-events: none;
            mix-blend-mode: screen;
            z-index: 2;
        }

        .brand-logo {
            position: relative;
            z-index: 5;
            width: auto;
            height: 32px;
            border-radius: 5px;
            transition: transform 0.2s ease, filter 0.2s ease;
            animation: logoSolidify 4s ease-in-out infinite;
        }

        @keyframes logoSolidify {
            0%, 20% { transform: scale(0.96); filter: brightness(0.92); }
            45%, 55% { transform: scale(1.04); filter: brightness(1.1); }
            70%, 100% { transform: scale(1); filter: brightness(1); }
        }

        @keyframes pageFlip1 {
            0%, 100% { transform: translate(0, 0) rotateX(0deg); opacity: 0.9; }
            20% { transform: translate(4px, -6px) rotateX(72deg); opacity: 0.5; }
            40% { transform: translate(8px, -10px) rotateX(90deg); opacity: 0.24; }
            60% { transform: translate(6px, -8px) rotateX(76deg); opacity: 0.38; }
            80% { transform: translate(2px, -4px) rotateX(36deg); opacity: 0.7; }
        }

        @keyframes pageFlip2 {
            0%, 100% { transform: translate(0, 0) rotateX(0deg); opacity: 0.92; }
            20% { transform: translate(2px, -5px) rotateX(70deg); opacity: 0.56; }
            40% { transform: translate(6px, -9px) rotateX(88deg); opacity: 0.22; }
            60% { transform: translate(4px, -7px) rotateX(68deg); opacity: 0.44; }
            80% { transform: translate(1px, -3px) rotateX(32deg); opacity: 0.75; }
        }

        @keyframes pageFlip3 {
            0%, 100% { transform: translate(0, 0) rotateX(0deg); opacity: 0.94; }
            20% { transform: translate(0, -4px) rotateX(66deg); opacity: 0.6; }
            40% { transform: translate(4px, -8px) rotateX(86deg); opacity: 0.26; }
            60% { transform: translate(2px, -6px) rotateX(62deg); opacity: 0.48; }
            80% { transform: translate(0px, -2px) rotateX(30deg); opacity: 0.78; }
        }

        @keyframes pageFlip4 {
            0%, 100% { transform: translate(0, 0) rotateX(0deg); opacity: 0.96; }
            20% { transform: translate(-2px, -3px) rotateX(60deg); opacity: 0.66; }
            40% { transform: translate(2px, -7px) rotateX(84deg); opacity: 0.3; }
            60% { transform: translate(0px, -5px) rotateX(58deg); opacity: 0.5; }
            80% { transform: translate(-1px, -1px) rotateX(28deg); opacity: 0.8; }
        }

        .navbar-title {
            font-size: 18px;
            font-weight: 700;
            letter-spacing: -0.01em;
            margin: 0;
            white-space: nowrap;
        }

        body.theme-light {
            background: #f8fafc;
            color: #0f1724;
        }
        body.theme-light .followup-calendar-overlay {
            background: rgba(255,255,255,0.96);
            color: #0f1724;
        }
        body.theme-light .theme-emoji-btn,
        body.theme-light .logout-btn {
            background: rgba(15,23,42,0.18);
            color: #f8fafc;
            border-color: rgba(248,250,252,0.28);
        }
        body.theme-light .dashboard-title h2 {
            color: #0f1724;
        }
        body.theme-light .dashboard-title p,
        body.theme-light .role-dropdown-wrapper label {
            color: #475569;
        }
        body.theme-light .dashboard-ai-search-input {
            background: rgba(255,255,255,0.95);
            color: #0f1724;
            border-color: rgba(148,163,184,0.35);
        }
        body.theme-light .dashboard-ai-search-input::placeholder {
            color: #6b7280;
        }

        body.theme-warm {
            background: #fffaf0;
            color: #1f2937;
        }
        body.theme-warm .followup-calendar-overlay {
            background: rgba(255,255,255,0.94);
            color: #1f2937;
        }
        body.theme-warm .theme-emoji-btn,
        body.theme-warm .logout-btn {
            background: rgba(15,23,42,0.18);
            color: #fffdfa;
            border-color: rgba(255,250,240,0.28);
        }
        body.theme-warm .dashboard-title h2 {
            color: #1f2937;
        }
        body.theme-warm .dashboard-title p,
        body.theme-warm .role-dropdown-wrapper label {
            color: #475569;
        }
        body.theme-warm .dashboard-ai-search-input {
            background: rgba(255,255,255,0.94);
            color: #1f2937;
            border-color: rgba(148,163,184,0.35);
        }
        body.theme-warm .dashboard-ai-search-input::placeholder {
            color: #6b7280;
        }

        body.theme-dark {
            background: #0b1220;
            color: #e2e8f0;
        }
        body.theme-dark .followup-calendar-overlay {
            background: rgba(15,23,42,0.92);
            color: #e2e8f0;
        }
        body.theme-dark .theme-emoji-btn,
        body.theme-dark .logout-btn {
            background: rgba(255,255,255,0.08);
            color: #e2e8f0;
            border-color: rgba(255,255,255,0.14);
        }
        body.theme-dark .dashboard-title h2,
        body.theme-dark .dashboard-title p,
        body.theme-dark .role-dropdown-wrapper label,
        body.theme-dark .role-dropdown {
            color: #e2e8f0;
        }
        body.theme-dark .role-dropdown-wrapper label {
            opacity: 0.92;
        }
        body.theme-dark .dashboard-ai-search-input {
            background: rgba(255,255,255,0.08);
            color: #e2e8f0;
            border-color: rgba(255,255,255,0.14);
        }
        body.theme-dark .dashboard-ai-search-input::placeholder {
            color: rgba(226,232,240,0.7);
        }
        body.theme-dark .role-dropdown {
            background: rgba(255,255,255,0.08);
            border-color: rgba(255,255,255,0.14);
        }
        body.theme-dark .role-dropdown option {
            color: #e2e8f0;
            background: #0b1220;
        }
        body.theme-dark .dashboard-ai-search-input::placeholder {
            color: rgba(226,232,240,0.7);
        }
        body.theme-dark .dashboard-title h2,
        body.theme-dark .dashboard-title p {
            color: #e2e8f0;
        }
        body.theme-dark .dashboard-ai-search-input {
            background: rgba(255,255,255,0.08);
            color: #e2e8f0;
            border-color: rgba(255,255,255,0.14);
        }
        body.theme-dark .dashboard-ai-search-input::placeholder {
            color: rgba(226,232,240,0.7);
        }

        .hamburger {
            position: relative;
            min-width: 42px;
            height: 38px;
            border: none;
            background: rgba(255, 255, 255, 0.18);
            border-radius: 12px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            transition: background 0.2s ease, width 0.2s ease;
            overflow: hidden;
        }

        .hamburger:hover {
            background: rgba(255, 255, 255, 0.26);
        }

        .hamburger-line,
        .hamburger-label {
            position: absolute;
            transition: opacity 0.25s ease, transform 0.25s ease;
        }

        .hamburger-line {
            width: 18px;
            height: 2px;
            background: white;
            border-radius: 2px;
        }

        .hamburger-line:nth-child(1) {
            transform: translateY(-8px);
            opacity: 1;
        }

        .hamburger-line:nth-child(2) {
            opacity: 1;
        }

        .hamburger-line:nth-child(3) {
            transform: translateY(8px);
            opacity: 1;
        }

        .hamburger-label {
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.2em;
            opacity: 0;
            color: white;
            transform: scale(0.95);
            white-space: nowrap;
        }

        .hamburger.active {
            width: 56px;
        }

        .hamburger.active .hamburger-line:nth-child(1),
        .hamburger.active .hamburger-line:nth-child(2),
        .hamburger.active .hamburger-line:nth-child(3) {
            opacity: 0;
        }

        .hamburger.active .hamburger-label {
            opacity: 1;
            transform: scale(1);
        }

        .navbar .user-info {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .navbar-clock {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 4px 0;
            background: none;
            border: none;
            border-radius: 0;
            color: white;
            font-size: 0.95rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .navbar-clock span {
            display: inline-block;
            min-width: 5ch;
            text-align: right;
        }

        .theme-picker {
            position: relative;
        }

        .theme-emoji-btn {
            width: 40px;
            height: 40px;
            border: 1px solid rgba(255,255,255,0.28);
            border-radius: 50%;
            background: rgba(255,255,255,0.18);
            color: white;
            font-size: 20px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: background 0.3s ease, transform 0.3s ease, box-shadow 0.3s ease, border-color 0.3s ease;
            position: relative;
        }

        .theme-emoji-btn:hover {
            background: rgba(255,255,255,0.28);
            transform: translateY(-2px) scale(1.05);
            box-shadow: 0 8px 24px rgba(255,255,255,0.15);
            border-color: rgba(255,255,255,0.4);
        }

        .theme-emoji-btn:active {
            transform: scale(0.95);
        }

        .theme-emoji-btn.active {
            background: linear-gradient(135deg, rgba(59,130,246,0.35), rgba(139,92,246,0.25));
            border-color: rgba(59,130,246,0.5);
            box-shadow: 0 0 15px rgba(59,130,246,0.25);
        }

        .theme-dropdown {
            position: absolute;
            right: 0;
            top: calc(100% + 10px);
            min-width: 160px;
            background: rgba(255,255,255,0.95);
            border: 1px solid rgba(148,163,184,0.25);
            border-radius: 14px;
            padding: 8px;
            display: none;
            flex-direction: column;
            gap: 6px;
            box-shadow: 0 35px 70px rgba(0, 0, 0, 0.1), inset 0 0 20px rgba(255,255,255,0.5);
            z-index: 10001;
            backdrop-filter: blur(16px);
            animation: slideDownFade 0.25s cubic-bezier(0.34, 1.56, 0.64, 1);
        }
        .theme-dropdown::before {
            content: '';
            position: absolute;
            top: -8px;
            right: 18px;
            width: 16px;
            height: 16px;
            background: rgba(255,255,255,0.95);
            transform: rotate(45deg);
            border-left: 1px solid rgba(148,163,184,0.25);
            border-top: 1px solid rgba(148,163,184,0.25);
            border-radius: 2px;
        }
        .theme-dropdown.open {
            display: flex !important;
        }

        @keyframes slideDownFade {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .theme-option {
            display: flex;
            align-items: center;
            gap: 8px;
            border: 2px solid rgba(148,163,184,0.2);
            background: rgba(241,245,249,0.6);
            color: #1e293b;
            padding: 8px 10px;
            border-radius: 10px;
            cursor: pointer;
            font-size: 0.9rem;
            font-weight: 500;
            transition: all 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
            box-shadow: inset 0 0 0 rgba(255,255,255,0), 0 2px 8px rgba(0,0,0,0.06);
            justify-content: space-between;
            position: relative;
            overflow: hidden;
        }

        .theme-option-content {
            display: flex;
            align-items: center;
            gap: 8px;
            flex: 1;
        }

        .theme-preview {
            width: 20px;
            height: 20px;
            border-radius: 50%;
            border: 1.5px solid rgba(100,116,139,0.3);
            flex-shrink: 0;
        }

        .theme-option[data-theme="light"] .theme-preview {
            background: #ffffff;
            border-color: rgba(100,116,139,0.4);
        }

        .theme-option[data-theme="warm"] .theme-preview {
            background: #fef5e7;
            border-color: rgba(180,140,60,0.4);
        }

        .theme-option[data-theme="dark"] .theme-preview {
            background: #000000;
            border-color: rgba(100,116,139,0.4);
        }

        .theme-option::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.15), transparent);
            transition: left 0.5s ease;
            pointer-events: none;
        }

        .theme-option:hover::before {
            left: 100%;
        }

        .theme-option:hover {
            background: rgba(226,232,240,0.8);
            transform: translateX(3px);
            box-shadow: 0 6px 16px rgba(0,0,0,0.1), inset 0 0 10px rgba(255,255,255,0.3);
            border-color: rgba(148,163,184,0.35);
        }

        .theme-option:focus-visible {
            outline: 2px solid rgba(59,130,246,0.65);
            outline-offset: 2px;
        }

        .theme-option.active {
            background: linear-gradient(135deg, rgba(59,130,246,0.15), rgba(139,92,246,0.1));
            border: 2px solid rgba(59,130,246,0.5);
            box-shadow: 0 0 12px rgba(59,130,246,0.25), inset 0 0 8px rgba(59,130,246,0.08);
            padding: 7px 9px;
        }

        .theme-option.active::after {
            content: '✓';
            font-weight: 700;
            font-size: 1rem;
            color: #3b82f6;
            margin-left: auto;
        }

        .theme-option:active {
            transform: scale(0.96);
        }

        .navbar .logout-btn {
            background: rgba(255, 255, 255, 0.2);
            color: white;
            border: 1px solid rgba(255, 255, 255, 0.3);
            padding: 8px 16px;
            border-radius: 4px;
            cursor: pointer;
            transition: all 0.3s ease;
            font-size: 13px;
            font-weight: 600;
        }

        .navbar .logout-btn:hover {
            background: rgba(255, 255, 255, 0.3);
        }

        /* ── User menu button ── */
        .user-menu-wrapper {
            position: relative;
        }
        .user-menu-btn {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 8px 18px;
            background: rgba(255,255,255,0.15);
            color: white;
            border: 1px solid rgba(255,255,255,0.35);
            border-radius: 8px;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
            letter-spacing: .02em;
            transition: background .2s, box-shadow .2s;
            white-space: nowrap;
        }
        .user-menu-btn:hover {
            background: rgba(255,255,255,0.25);
            box-shadow: 0 4px 16px rgba(0,0,0,.18);
        }
        .navbar-user-av {
            display: inline-flex; align-items: center; justify-content: center;
            width: 26px; height: 26px; border-radius: 50%;
            font-size: 16px; overflow: hidden; flex-shrink: 0;
        }
        .navbar-user-av--img { object-fit: cover; }

        /* ── Dropdown panel ── */
        .user-menu-dropdown {
            position: absolute;
            top: calc(100% + 8px);
            right: 0;
            min-width: 190px;
            background: rgba(255,255,255,0.72);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: 1px solid rgba(255,255,255,0.35);
            border-radius: 12px;
            padding: 5px 0;
            box-shadow: 0 16px 40px rgba(0,0,0,.15), 0 3px 10px rgba(0,0,0,.07);
            z-index: 10002;
            display: none;
            flex-direction: column;
            animation: userMenuSlide .2s cubic-bezier(.34,1.56,.64,1);
        }
        .user-menu-dropdown.open {
            display: flex;
        }
        @keyframes userMenuSlide {
            from { opacity:0; transform:translateY(-8px) scale(.97); }
            to   { opacity:1; transform:translateY(0)   scale(1);    }
        }

        /* Arrow notch */
        .user-menu-dropdown::before {
            content: '';
            position: absolute;
            top: -7px;
            right: 20px;
            width: 14px;
            height: 14px;
            background: rgba(255,255,255,0.72);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border-left: 1px solid rgba(255,255,255,0.35);
            border-top: 1px solid rgba(255,255,255,0.35);
            transform: rotate(45deg);
            border-radius: 2px;
        }

        /* Header section */
        .user-menu-header {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 13px 6px;
        }
        .user-menu-avatar {
            font-size: 22px; line-height: 1;
            width: 30px; height: 30px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            overflow: hidden; flex-shrink: 0;
        }
        .user-menu-name {
            font-size: 12px;
            font-weight: 700;
            color: #111827;
        }
        .user-menu-email {
            font-size: 10.5px;
            color: #6b7280;
            margin-top: 1px;
        }

        .user-menu-divider {
            height: 1px;
            background: rgba(241,245,249,0.6);
            margin: 3px 0;
        }

        /* Items */
        .user-menu-item {
            display: flex;
            align-items: center;
            gap: 8px;
            width: 100%;
            padding: 7px 13px;
            background: none;
            border: none;
            font-size: 12.5px;
            font-weight: 500;
            color: #1f2937;
            cursor: pointer;
            text-align: left;
            text-decoration: none;
            transition: background .15s;
            box-sizing: border-box;
        }
        .user-menu-item:hover {
            background: rgba(248,250,252,0.6);
        }
        .user-menu-icon {
            font-size: 13px;
            width: 18px;
            text-align: center;
            flex-shrink: 0;
        }
        .user-menu-item--has-sub {
            justify-content: space-between;
        }
        .user-menu-chevron {
            font-size: 16px;
            color: #9ca3af;
            transition: transform .2s;
            margin-left: auto;
        }
        .user-menu-chevron.open {
            transform: rotate(90deg);
        }
        .user-menu-item--danger {
            color: #dc2626;
        }
        .user-menu-item--danger:hover {
            background: #fef2f2;
        }

        /* Inline theme sub-panel */
        .theme-hover-group { display: flex; flex-direction: column; }
        .user-menu-theme-panel {
            display: none;
            flex-direction: row;
            gap: 8px;
            padding: 2px 13px 8px;
            background: transparent;
        }
        .theme-hover-group:hover .user-menu-theme-panel { display: flex; }
        .user-menu-theme-panel .theme-option {
            font-size: 12.5px;
            padding: 6px 8px;
            border-radius: 8px;
        }

        /* Dot-only theme picker inside dropdown */
        .theme-dot-btn {
            background: none;
            border: none;
            padding: 3px;
            cursor: pointer;
            border-radius: 50%;
            transition: transform .18s, box-shadow .18s;
            display: flex; align-items: center; justify-content: center;
        }
        .theme-dot-btn:hover { transform: scale(1.25); }
        .theme-dot-btn.active .theme-dot {
            box-shadow: 0 0 0 3px rgba(99,102,241,.55);
        }
        .theme-dot {
            width: 26px; height: 26px; border-radius: 50%;
            border: 2px solid rgba(100,116,139,0.3);
            transition: box-shadow .18s;
        }
        .theme-dot--light { background: #f8fafc; border-color: rgba(100,116,139,0.4); }
        .theme-dot--warm  { background: linear-gradient(135deg,#fff8eb,#fed7aa); border-color: rgba(180,140,60,0.4); }
        .theme-dot--dark  { background: #0f172a; border-color: rgba(100,116,139,0.4); }

        .hamburger {
            background: transparent;
            border: none;
            color: white;
            font-size: 20px;
            margin-right: 12px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 6px 8px;
            border-radius: 6px;
        }

        :root {
            --sidebar-overlay-bg: rgba(0,0,0,0.3);
            --sidebar-bg: rgba(255,255,255,0.78);
            --sidebar-text: #1f2937;
            --sidebar-muted: #475569;
            --sidebar-border: #e2e8f0;
            --sidebar-panel-bg: #f8fafc;
            --sidebar-header-bg: linear-gradient(180deg, rgba(102,118,234,0.12), transparent 100%);
            --sidebar-hover-bg: #eef2ff;
            --sidebar-hover-text: #3730a3;
            --sidebar-active-bg: #eef2ff;
            --sidebar-active-text: #3730a3;
            --sidebar-arrow-bg: rgba(79, 70, 229, 0.12);
            --sidebar-arrow-color: #4338ca;
            --sidebar-shadow: 4px 0 20px rgba(15,23,42,0.12);
            --sidebar-submenu-bg: #ffffff;
            --sidebar-auth-border: #e5e7eb;
            --sidebar-refresh-bg: #f3f4f6;
            --sidebar-refresh-text: #374151;
            --sidebar-refresh-border: #d1d5db;
            --sidebar-refresh-hover-bg: #e5e7eb;
            --sidebar-refresh-hover-border: #9ca3af;
        }

        body.theme-light {
            --sidebar-overlay-bg: rgba(15,23,42,0.28);
            --sidebar-bg: rgba(248,250,252,0.78);
            --sidebar-text: #0f1724;
            --sidebar-muted: #475569;
            --sidebar-border: #e2e8f0;
            --sidebar-panel-bg: #ffffff;
            --sidebar-header-bg: linear-gradient(180deg, rgba(99,102,241,0.14), transparent 100%);
            --sidebar-hover-bg: #e2e8f0;
            --sidebar-hover-text: #111827;
            --sidebar-active-bg: #dbeafe;
            --sidebar-active-text: #1d4ed8;
            --sidebar-arrow-bg: rgba(79, 70, 229, 0.14);
            --sidebar-arrow-color: #4338ca;
            --sidebar-shadow: 4px 0 20px rgba(15,23,42,0.12);
            --sidebar-submenu-bg: #ffffff;
            --sidebar-auth-border: #cbd5e1;
            --sidebar-refresh-bg: #f1f5f9;
            --sidebar-refresh-text: #334155;
            --sidebar-refresh-border: #cbd5e1;
            --sidebar-refresh-hover-bg: #e2e8f0;
            --sidebar-refresh-hover-border: #94a3b8;
        }

        body.theme-warm {
            --sidebar-overlay-bg: rgba(120,53,15,0.24);
            --sidebar-bg: rgba(255,248,235,0.78);
            --sidebar-text: #1f2937;
            --sidebar-muted: #6b7280;
            --sidebar-border: #f5d8b4;
            --sidebar-panel-bg: #fffdf7;
            --sidebar-header-bg: linear-gradient(180deg, rgba(217,119,6,0.16), transparent 100%);
            --sidebar-hover-bg: #fde7c8;
            --sidebar-hover-text: #9a2c00;
            --sidebar-active-bg: #fde7c8;
            --sidebar-active-text: #b45309;
            --sidebar-arrow-bg: rgba(217,119,6,0.16);
            --sidebar-arrow-color: #b45309;
            --sidebar-shadow: 4px 0 20px rgba(120,53,15,0.14);
            --sidebar-submenu-bg: #fffdf7;
            --sidebar-auth-border: #f5d8b4;
            --sidebar-refresh-bg: #fff1db;
            --sidebar-refresh-text: #7c2d12;
            --sidebar-refresh-border: #f2c38c;
            --sidebar-refresh-hover-bg: #ffe7c3;
            --sidebar-refresh-hover-border: #f59e0b;
        }

        body.theme-dark {
            --sidebar-overlay-bg: rgba(2,6,23,0.5);
            --sidebar-bg: rgba(15,23,42,0.80);
            --sidebar-text: #e2e8f0;
            --sidebar-muted: #cbd5e1;
            --sidebar-border: rgba(148,163,184,0.25);
            --sidebar-panel-bg: #111827;
            --sidebar-header-bg: linear-gradient(180deg, rgba(59,130,246,0.20), transparent 100%);
            --sidebar-hover-bg: #1e293b;
            --sidebar-hover-text: #f8fafc;
            --sidebar-active-bg: #1d4ed8;
            --sidebar-active-text: #eff6ff;
            --sidebar-arrow-bg: rgba(59,130,246,0.18);
            --sidebar-arrow-color: #bfdbfe;
            --sidebar-shadow: 4px 0 24px rgba(2,6,23,0.32);
            --sidebar-submenu-bg: #111827;
            --sidebar-auth-border: rgba(148,163,184,0.24);
            --sidebar-refresh-bg: rgba(255,255,255,0.08);
            --sidebar-refresh-text: #e2e8f0;
            --sidebar-refresh-border: rgba(255,255,255,0.14);
            --sidebar-refresh-hover-bg: rgba(255,255,255,0.14);
            --sidebar-refresh-hover-border: rgba(255,255,255,0.24);
        }

        .sidebar-overlay {
            position: fixed;
            inset: 0;
            background: var(--sidebar-overlay-bg);
            display: none;
            z-index: 10001;
        }

        .sidebar-overlay.visible { 
            display: block; 
        }

        .sidebar {
            position: fixed;
            left: -300px;
            top: 10px;
            width: 272px;
            height: calc(100% - 20px);
            background: var(--sidebar-bg);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            color: var(--sidebar-text);
            box-shadow: var(--sidebar-shadow);
            border-radius: 0 20px 20px 0;
            transition: left 0.22s ease, background 0.2s ease, color 0.2s ease;
            z-index: 10002;
            overflow-y: auto;
            padding: 18px;
        }

        .sidebar.open {
            left: 0;
        }

        .sidebar-header {
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 16px;
            padding: 14px 0 8px;
            background: var(--sidebar-header-bg);
            border-radius: 0 0 16px 16px;
        }

        .sidebar-brand-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            text-decoration: none;
        }

        .sidebar-brand-image {
            max-width: 170px;
            width: 100%;
            height: auto;
            border-radius: 12px;
            box-shadow: 0 8px 24px rgba(17, 24, 39, 0.08);
        }

        .sidebar-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-top: 16px;
        }

        .sidebar-category {
            border-radius: 14px;
            overflow: hidden;
            border: 1px solid var(--sidebar-border);
            background: var(--sidebar-panel-bg);
            transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
        }

        .sidebar-category:hover {
            border-color: var(--sidebar-arrow-color);
            box-shadow: 0 12px 30px rgba(99, 102, 241, 0.08);
        }

        .sidebar-category-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 16px;
            background: var(--sidebar-panel-bg);
            color: var(--sidebar-text);
            font-weight: 700;
            cursor: pointer;
            transition: background 0.2s ease, color 0.2s ease;
        }

        .sidebar-category-header:hover {
            background: var(--sidebar-hover-bg);
        }

        .sidebar-category-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-right: 10px;
            font-size: 16px;
        }

        .sidebar-category-label {
            flex: 1;
            text-align: left;
        }

        .sidebar-category-arrow {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 24px;
            height: 24px;
            border-radius: 999px;
            background: var(--sidebar-arrow-bg);
            color: var(--sidebar-arrow-color);
            transition: transform 0.2s ease;
        }

        .sidebar-category-header:hover .sidebar-category-arrow {
            transform: rotate(90deg);
        }

        .sidebar-category.open .sidebar-category-arrow {
            transform: rotate(90deg);
        }

        .sidebar-submenu {
            max-height: 0;
            opacity: 0;
            visibility: hidden;
            overflow: hidden;
            background: var(--sidebar-submenu-bg);
            transition: max-height 0.25s ease, opacity 0.25s ease;
            padding: 0;
        }

        .sidebar-category:hover .sidebar-submenu,
        .sidebar-category.open .sidebar-submenu {
            max-height: 1000px;
            opacity: 1;
            visibility: visible;
        }

        .sidebar-submenu {
            border-top: 1px solid var(--sidebar-border);
        }

        .sidebar-item {
            text-align: left;
            padding: 12px 14px;
            border-radius: 0;
            background: transparent;
            border: none;
            cursor: pointer;
            font-weight: 600;
            color: var(--sidebar-text);
            transition: all 0.2s ease;
        }

        .sidebar-item:hover {
            background: var(--sidebar-hover-bg);
            color: var(--sidebar-hover-text);
            transform: translateX(2px);
        }

        .sidebar-item.active {
            background: var(--sidebar-active-bg);
            color: var(--sidebar-active-text);
            box-shadow: 0 8px 20px rgba(99,102,241,0.08);
        }

        /* Google Account Sync Button */
        .sidebar-auth-section {
            display: flex;
            flex-direction: column;
            gap: 8px;
            padding: 12px 0;
            margin-top: 12px;
            border-top: 1px solid var(--sidebar-auth-border);
            padding-top: 12px;
        }

        .sidebar-auth-button {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 12px;
            background: linear-gradient(135deg, #4285f4 0%, #2d5ac6 100%);
            color: white;
            border: none;
            border-radius: 8px;
            font-weight: 600;
            font-size: 13px;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 2px 8px rgba(66, 133, 244, 0.3);
        }

        .sidebar-auth-button:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(66, 133, 244, 0.4);
        }

        .sidebar-auth-button:active {
            transform: translateY(0);
        }

        .sidebar-refresh-link {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 8px 12px;
            background: var(--sidebar-refresh-bg);
            color: var(--sidebar-refresh-text);
            border: 1px solid var(--sidebar-refresh-border);
            border-radius: 6px;
            font-weight: 500;
            font-size: 12px;
            cursor: pointer;
            transition: all 0.2s ease;
            text-decoration: none;
        }

        .sidebar-refresh-link:hover {
            background: var(--sidebar-refresh-hover-bg);
            border-color: var(--sidebar-refresh-hover-border);
        }

        .campaign-dashboard-view {
            display: none;
            padding: 8px 0 24px;
        }

        /* ── (inbox three-pane removed — inbox now lives inside messenger) */
        #inboxView_REMOVED {
            display: none;
            flex-direction: row;
            height: calc(100vh - 56px);
            background: #f8fafc;
            overflow: hidden;
        }
        .ibx-rail {
            width: 190px; flex-shrink: 0;
            background: #fff; border-right: 1px solid #e2e8f0;
            display: flex; flex-direction: column;
            padding: 10px 0;
            overflow-y: auto;
        }
        .ibx-compose-btn {
            margin: 0 10px 10px; padding: 8px 14px;
            background: #3b82f6; color: #fff; border: none; border-radius: 8px;
            font-size: 12.5px; font-weight: 600; cursor: pointer;
            display: flex; align-items: center; gap: 6px;
        }
        .ibx-compose-btn:hover { background: #2563eb; }
        .ibx-rail-section {
            padding: 6px 14px 3px; font-size: 10px; font-weight: 700;
            letter-spacing: 0.07em; color: #94a3b8; text-transform: uppercase;
        }
        .ibx-rail-item {
            display: flex; align-items: center; gap: 8px;
            padding: 7px 14px; font-size: 12.5px; color: #475569;
            cursor: pointer; border-left: 2px solid transparent;
            transition: background 0.1s;
        }
        .ibx-rail-item:hover { background: #f8fafc; }
        .ibx-rail-item.active { background: #eff6ff; color: #1d4ed8; border-left-color: #3b82f6; font-weight: 600; }
        .ibx-rail-item svg { flex-shrink: 0; opacity: 0.65; }
        .ibx-rail-item.active svg { opacity: 1; }
        .ibx-rail-divider { height: 1px; background: #e2e8f0; margin: 6px 0; }
        .ibx-badge {
            margin-left: auto; background: #3b82f6; color: #fff;
            font-size: 10px; font-weight: 700; padding: 1px 6px;
            border-radius: 10px; min-width: 18px; text-align: center;
        }
        .ibx-badge:empty { display: none; }
        .ibx-badge--green  { background: #10b981; }
        .ibx-badge--amber  { background: #f59e0b; }

        /* Email list */
        .ibx-list {
            width: 310px; flex-shrink: 0;
            border-right: 1px solid #e2e8f0;
            background: #fff; display: flex; flex-direction: column;
            overflow: hidden;
        }
        .ibx-list-head {
            padding: 12px 12px 8px; border-bottom: 1px solid #e2e8f0; flex-shrink: 0;
        }
        .ibx-list-title { font-size: 14px; font-weight: 700; color: #0f172a; margin-bottom: 8px; }
        .ibx-search-wrap {
            display: flex; align-items: center; gap: 6px;
            background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 7px;
            padding: 5px 10px; margin-bottom: 8px;
        }
        .ibx-search-input { border: none; background: transparent; outline: none; font-size: 12px; color: #0f172a; flex: 1; }
        .ibx-search-input::placeholder { color: #cbd5e1; }
        .ibx-tabs { display: flex; gap: 2px; }
        .ibx-tab {
            padding: 4px 10px; border-radius: 5px; font-size: 11.5px;
            cursor: pointer; color: #475569; border: none; background: transparent;
        }
        .ibx-tab.active { background: #eff6ff; color: #1d4ed8; font-weight: 600; }
        .ibx-tab:hover:not(.active) { background: #f8fafc; }
        .ibx-list-scroll { flex: 1; overflow-y: auto; }
        .ibx-list-scroll::-webkit-scrollbar { width: 4px; }
        .ibx-list-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 2px; }
        .ibx-list-empty { padding: 32px 16px; text-align: center; color: #94a3b8; font-size: 12.5px; }
        .ibx-row {
            display: flex; padding: 10px 12px; gap: 9px;
            cursor: pointer; border-bottom: 1px solid #f1f5f9;
            transition: background 0.1s;
        }
        .ibx-row:hover { background: #f8fafc; }
        .ibx-row.active { background: #eff6ff; }
        .ibx-unread-dot {
            width: 7px; height: 7px; border-radius: 50%; background: #3b82f6;
            flex-shrink: 0; margin-top: 5px;
        }
        .ibx-row.read .ibx-unread-dot { background: transparent; }
        .ibx-row-body { flex: 1; min-width: 0; }
        .ibx-row-top { display: flex; justify-content: space-between; align-items: baseline; gap: 4px; margin-bottom: 1px; }
        .ibx-row-sender { font-size: 12.5px; color: #475569; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; flex: 1; min-width: 0; }
        .ibx-row.read .ibx-row-sender { font-weight: 400; }
        .ibx-row:not(.read) .ibx-row-sender { font-weight: 700; color: #0f172a; }
        .ibx-row-time { font-size: 10.5px; color: #94a3b8; flex-shrink: 0; font-variant-numeric: tabular-nums; }
        .ibx-row-subject { font-size: 12px; color: #475569; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-bottom: 2px; }
        .ibx-row:not(.read) .ibx-row-subject { font-weight: 600; color: #0f172a; }
        .ibx-row-snippet { font-size: 11.5px; color: #94a3b8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .ibx-row-tags { display: flex; gap: 3px; margin-top: 4px; flex-wrap: wrap; }
        .ibx-tag {
            font-size: 10px; font-weight: 600; padding: 1px 6px; border-radius: 4px;
        }
        .ibx-tag-lead    { background: #ecfdf5; color: #065f46; }
        .ibx-tag-unknown { background: #fffbeb; color: #92400e; }
        .ibx-tag-cc      { background: #f3e8ff; color: #6b21a8; }
        .ibx-tag-sent    { background: #f8fafc; color: #94a3b8; border: 1px solid #e2e8f0; }

        /* Detail pane */
        .ibx-detail {
            flex: 1; overflow-y: auto; background: #f8fafc;
            display: flex; flex-direction: column;
        }
        .ibx-detail::-webkit-scrollbar { width: 5px; }
        .ibx-detail::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 3px; }
        .ibx-detail-empty {
            flex: 1; display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            gap: 10px; color: #94a3b8;
        }
        .ibx-detail-empty p { font-size: 13px; }
        .ibx-detail-toolbar {
            padding: 10px 18px; display: flex; align-items: center; gap: 6px;
            background: #fff; border-bottom: 1px solid #e2e8f0; flex-shrink: 0;
        }
        .ibx-action-btn {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 5px 11px; border: 1px solid #e2e8f0; border-radius: 6px;
            background: #fff; font-size: 12px; color: #475569; cursor: pointer;
            transition: background 0.1s, border-color 0.1s, color 0.1s;
        }
        .ibx-action-btn:hover { background: #f8fafc; border-color: #3b82f6; color: #3b82f6; }
        .ibx-action-sep { width: 1px; height: 18px; background: #e2e8f0; margin: 0 2px; }
        .ibx-lead-banner {
            margin: 14px 18px 0; padding: 10px 14px;
            background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 10px;
            display: flex; align-items: center; gap: 10px; flex-shrink: 0;
        }
        .ibx-lead-banner-text { flex: 1; font-size: 12px; color: #065f46; }
        .ibx-lead-banner-link { font-size: 12px; color: #3b82f6; font-weight: 600; cursor: pointer; white-space: nowrap; }
        .ibx-unknown-banner {
            margin: 14px 18px 0; padding: 10px 14px;
            background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px;
            display: flex; align-items: center; gap: 10px; flex-shrink: 0;
        }
        .ibx-unknown-banner-text { flex: 1; }
        .ibx-unknown-banner-text strong { display: block; font-size: 12.5px; color: #78350f; margin-bottom: 2px; }
        .ibx-unknown-banner-text span { font-size: 11.5px; color: #92400e; }
        .ibx-create-btn {
            padding: 6px 14px; background: #f59e0b; color: #fff;
            border: none; border-radius: 7px; font-size: 12px; font-weight: 600;
            cursor: pointer; white-space: nowrap; flex-shrink: 0;
        }
        .ibx-create-btn:hover { background: #d97706; }
        .ibx-email-card {
            margin: 12px 18px; background: #fff; border: 1px solid #e2e8f0;
            border-radius: 12px; overflow: hidden; flex-shrink: 0;
        }
        .ibx-email-head { padding: 14px 18px 12px; border-bottom: 1px solid #f1f5f9; }
        .ibx-email-subject { font-size: 15px; font-weight: 700; color: #0f172a; margin-bottom: 10px; }
        .ibx-meta-row { display: flex; align-items: baseline; gap: 6px; font-size: 12px; color: #475569; margin-bottom: 3px; }
        .ibx-meta-lbl { font-weight: 600; color: #94a3b8; min-width: 30px; font-size: 11px; letter-spacing: 0.04em; text-transform: uppercase; }
        .ibx-meta-val { color: #0f172a; font-weight: 500; flex: 1; }
        .ibx-meta-time { margin-left: auto; font-size: 11px; color: #94a3b8; font-variant-numeric: tabular-nums; flex-shrink: 0; }
        .ibx-email-body { padding: 18px; font-size: 13.5px; line-height: 1.65; color: #0f172a; }
        .ibx-email-body p { margin-bottom: 10px; }
        .ibx-email-iframe { width: 100%; border: none; display: block; min-height: 100px; }
        .ibx-reply-box {
            margin: 4px 18px 18px; background: #fff; border: 1px solid #cbd5e1;
            border-radius: 12px; overflow: hidden; flex-shrink: 0;
        }
        .ibx-reply-head {
            padding: 9px 14px; border-bottom: 1px solid #e2e8f0;
            font-size: 12px; color: #475569; display: flex; align-items: center; gap: 6px;
        }
        .ibx-reply-head strong { color: #0f172a; }
        .ibx-reply-textarea {
            width: 100%; min-height: 90px; padding: 12px 16px;
            border: none; resize: none; font-family: inherit;
            font-size: 13px; color: #0f172a; outline: none; background: transparent;
        }
        .ibx-reply-footer {
            padding: 8px 14px; display: flex; align-items: center; gap: 6px;
            border-top: 1px solid #e2e8f0;
        }
        .ibx-send-btn {
            padding: 6px 16px; background: #3b82f6; color: #fff; border: none;
            border-radius: 7px; font-size: 12.5px; font-weight: 600; cursor: pointer;
            display: flex; align-items: center; gap: 5px;
        }
        .ibx-send-btn:hover { background: #2563eb; }
        .ibx-discard-btn {
            margin-left: auto; font-size: 12px; color: #94a3b8;
            cursor: pointer; background: none; border: none;
        }
        .ibx-discard-btn:hover { color: #ef4444; }

        .campaign-dashboard-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 20px;
        }

        .campaign-dashboard-header h2 {
            margin: 0 0 4px;
            font-size: 28px;
        }

        .campaign-dashboard-header p {
            margin: 0;
            color: var(--sidebar-muted, #475569);
        }

        .campaign-back-btn,
        .campaign-action-btn,
        .campaign-secondary-btn {
            border: none;
            border-radius: 999px;
            padding: 10px 16px;
            font-weight: 700;
            cursor: pointer;
        }

        .campaign-back-btn {
            background: rgba(59, 130, 246, 0.14);
            color: #1d4ed8;
        }

        .campaign-action-btn {
            background: linear-gradient(135deg, #2563eb, #1d4ed8);
            color: #ffffff;
        }

        .campaign-secondary-btn {
            background: #f1f5f9;
            color: #334155;
        }

        .campaign-metrics-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }

        .campaign-carousel-wrapper {
            margin-bottom: 18px;
        }

        .campaign-show-card {
            min-width: 240px;
            flex: 0 0 240px;
        }

        .campaign-show-metrics {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 8px;
            margin-top: 12px;
        }

        .campaign-stat-pill {
            display: flex;
            flex-direction: column;
            gap: 4px;
            padding: 8px;
            border-radius: 10px;
            background: rgba(59, 130, 246, 0.08);
            color: #1d4ed8;
            font-size: 11px;
            font-weight: 700;
        }

        .campaign-stat-pill strong {
            font-size: 14px;
            color: #0f172a;
        }

        .campaign-card-footer {
            margin-top: 10px;
            font-size: 12px;
            color: #2563eb;
            font-weight: 700;
        }

        .campaign-grid-two {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 16px;
        }

        .campaign-panel {
            background: var(--sidebar-panel-bg, #ffffff);
            border: 1px solid var(--sidebar-border, #e2e8f0);
            border-radius: 16px;
            padding: 16px;
            box-shadow: 0 8px 24px rgba(15, 23, 42, 0.06);
        }

        .campaign-panel-header {
            font-size: 16px;
            font-weight: 800;
            margin-bottom: 12px;
        }

        .campaign-chart-wrap {
            height: 280px;
        }

        .campaign-compose-form {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .campaign-compose-form label {
            display: flex;
            flex-direction: column;
            gap: 6px;
            font-size: 13px;
            font-weight: 700;
            color: var(--sidebar-muted, #475569);
        }

        .campaign-compose-form input,
        .campaign-compose-form textarea {
            border: 1px solid var(--sidebar-border, #e2e8f0);
            border-radius: 10px;
            padding: 10px 12px;
            font: inherit;
            background: var(--sidebar-submenu-bg, #ffffff);
            color: inherit;
        }

        .campaign-upload-hint {
            font-size: 12px;
            color: var(--sidebar-muted, #475569);
            line-height: 1.45;
            margin-top: -2px;
        }

        .campaign-upload-status {
            border-radius: 10px;
            padding: 10px 12px;
            font-size: 12px;
            font-weight: 700;
            background: rgba(37, 99, 235, 0.08);
            color: #1d4ed8;
            border: 1px solid rgba(37, 99, 235, 0.16);
        }

        .campaign-upload-status.error {
            background: rgba(239, 68, 68, 0.08);
            color: #dc2626;
            border-color: rgba(239, 68, 68, 0.2);
        }

        .campaign-form-row {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .campaign-leads-toolbar {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-bottom: 10px;
        }

        .campaign-leads-search {
            border: 1px solid var(--sidebar-border, #e2e8f0);
            border-radius: 10px;
            padding: 10px 12px;
            font: inherit;
            background: var(--sidebar-submenu-bg, #ffffff);
            color: inherit;
        }

        .campaign-leads-hint {
            font-size: 12px;
            color: var(--sidebar-muted, #475569);
        }

        .campaign-leads-table-wrap {
            overflow-x: auto;
        }

        .campaign-leads-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12px;
        }

        .campaign-leads-table th,
        .campaign-leads-table td {
            padding: 8px 8px;
            text-align: left;
            border-bottom: 1px solid var(--sidebar-border, #e2e8f0);
            vertical-align: top;
        }

        .campaign-leads-table th {
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--sidebar-muted, #475569);
        }

        .campaign-empty-state {
            text-align: center;
            color: var(--sidebar-muted, #475569);
            padding: 18px 8px;
        }

        .campaign-replies-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
            max-height: 320px;
            overflow-y: auto;
            padding-right: 4px;
        }

        .campaign-reply-item {
            border: 1px solid var(--sidebar-border, #e2e8f0);
            border-radius: 10px;
            padding: 10px 12px;
            background: rgba(15, 23, 42, 0.03);
        }

        .campaign-reply-item strong {
            display: block;
            margin-bottom: 4px;
        }

        .campaign-thread {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .campaign-thread-header {
            display: flex;
            flex-direction: column;
            gap: 4px;
            color: var(--sidebar-muted, #475569);
        }

        .campaign-thread-body {
            padding: 10px 12px;
            border-radius: 12px;
            background: rgba(59, 130, 246, 0.08);
        }

        .campaign-thread-actions {
            display: flex;
            gap: 10px;
        }

        .container {
            max-width: 100%;
            width: 100%;
            margin: 0 auto;
            padding: 16px 14px 24px;
        }

        .header {
            margin-bottom: 18px;
        }

        .header h2 {
            font-size: 28px;
            margin-bottom: 8px;
            color: #333;
        }

        .header p {
            color: #666;
            font-size: 13px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 12px;
            margin-bottom: 24px;
        }

        body.sheet-mode .container {
            padding: 0;
        }

        body.sheet-mode .sheets-container {
            border-radius: 0;
            box-shadow: none;
            margin-bottom: 0;
        }

        html, body {
            min-height: 100%;
            overflow-x: hidden;
        }

        body.sheet-mode {
            overflow-x: hidden;
            overflow-y: auto;
        }

        .sheet-header-row {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            background: #f8fafc;
            border-bottom: 1px solid #e5e7eb;
            font-size: 14px;
            font-weight: 600;
            color: #111827;
        }

        .sheet-header-left {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            min-width: 240px;
        }

        .sheet-header-name {
            font-size: 15px;
            font-weight: 700;
            color: #111827;
            white-space: nowrap;
        }

        .sheet-header-filter {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .sheet-filter-label {
            font-size: 13px;
            color: #4b5563;
            font-weight: 700;
            white-space: nowrap;
        }

        .sheet-filter-select {
            border: 1px solid #d1d5db;
            border-radius: 10px;
            padding: 8px 12px;
            background: white;
            color: #111827;
            font-size: 13px;
            min-width: 180px;
            appearance: none;
        }

        .sheet-header-stats {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            align-items: center;
            justify-content: flex-end;
            flex: 2 1 500px;
            min-width: 220px;
        }

        .sheet-header-stat-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            min-width: 170px;
            padding: 10px 14px;
            border-radius: 10px;
            background: white;
            box-shadow: 0 2px 8px rgba(17, 24, 39, 0.06);
            border-left: 4px solid transparent;
            gap: 8px;
        }

        .sheet-header-stat-card.total { border-left-color: #667eea; }
        .sheet-header-stat-card.meetings { border-left-color: #f6c85f; }
        .sheet-header-stat-card.happy { border-left-color: #7fc289; }
        .sheet-header-stat-card.confirmed { border-left-color: #4a8f44; }

        .sheet-header-stat-card .label {
            color: #4b5563;
            font-size: 12px;
            font-weight: 700;
        }

        .sheet-header-stat-card .value {
            color: #111827;
            font-size: 15px;
            font-weight: 700;
            white-space: nowrap;
        }

        .stat-card {
            background: white;
            border-radius: 10px;
            padding: 14px 16px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08);
            border-left: 4px solid #667eea;
            min-height: 90px;
        }

        .stat-card-label {
            font-size: 11px;
            color: #7c7c7c;
            text-transform: uppercase;
            font-weight: 700;
            margin-bottom: 6px;
            letter-spacing: 0.4px;
        }

        .stat-card-value {
            font-size: 28px;
            font-weight: 700;
            color: #222;
        }

        .stat-card-change {
            font-size: 12px;
            color: #666;
            margin-top: 8px;
        }

        .sheets-container {
            background: white;
            border-radius: 8px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08);
            overflow: hidden;
            margin-bottom: 0;
            display: none;
            width: 100%;
        }

        .sheets-container.active {
            display: block;
        }

        .sheets-header {
            padding: 12px 16px;
            background: #f8fafc;
            border-bottom: 1px solid #e5e7eb;
            font-weight: 600;
            color: #111827;
            font-size: 14px;
        }

        .sheets-iframe {
            width: 100%;
            height: 100%;
            border: none;
            display: block;
        }

        /* Hide sheet tabs and other UI elements in embedded view */
        .sheets-iframe-wrapper {
            position: relative;
            width: 100%;
            height: calc(100vh - 130px);
            overflow: hidden;
            background: white;
        }

        /* Hide sheet tabs at the bottom of Google Sheets iframe */
        .sheets-iframe {
            /* This helps prevent users from interacting with the sheet selector */
            pointer-events: auto;
        }

        .table-wrapper {
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            overflow: hidden;
            margin-bottom: 40px;
        }

        .table-header {
            padding: 20px 30px;
            border-bottom: 1px solid #e5e7eb;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .table-header h3 {
            font-size: 18px;
            color: #333;
        }

        .table-scroll {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }

        table thead {
            background: #f8f9fa;
            position: sticky;
            top: 0;
            z-index: 10;
        }

        table th {
            padding: 15px 12px;
            text-align: left;
            font-weight: 600;
            color: #666;
            border-bottom: 2px solid #e5e7eb;
            white-space: nowrap;
        }

        table tbody tr {
            border-bottom: 1px solid #e5e7eb;
            transition: box-shadow 0.2s ease;
        }

        table tbody tr:hover {
            box-shadow: inset 0 0 0 2px rgba(102, 126, 234, 0.1);
        }

        table td {
            padding: 15px 12px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 200px;
        }

        table tbody tr[data-color="red"] {
            background-color: #fecaca;
            font-weight: 600;
        }

        table tbody tr[data-color="dark-green"] {
            background-color: #16a34a;
            color: white;
        }

        table tbody tr[data-color="light-green"] {
            background-color: #bbf7d0;
        }

        table tbody tr[data-color="yellow"] {
            background-color: #fef08a;
        }

        .btn-group {
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .btn-small {
            background: #667eea;
            color: white;
            border: none;
            padding: 6px 10px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 11px;
            font-weight: 600;
            transition: all 0.2s ease;
            white-space: nowrap;
        }

        .btn-small:hover {
            background: #764ba2;
            transform: translateY(-1px);
        }

        .btn-sumup {
            background: #10b981;
            color: white;
            border: none;
            padding: 6px 10px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 11px;
            font-weight: 600;
            transition: all 0.2s ease;
            white-space: nowrap;
        }

        .btn-sumup:hover {
            background: #059669;
            transform: translateY(-1px);
        }

        .sumup-input-container {
            display: block;
            width: 100%;
            margin: 0;
            padding: 0;
        }

        .sumup-input {
            width: 100%;
            min-width: 0;
            margin: 0;
            padding: 0;
            border: none;
            background: transparent;
            color: inherit;
            font: inherit;
            font-size: 11px;
            box-sizing: border-box;
        }

        .sumup-input:focus {
            outline: none;
        }

        .status-badge {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 4px;
            background: rgba(102, 126, 234, 0.1);
            color: #667eea;
            font-size: 11px;
            font-weight: 600;
        }

        .ui-notification {
            position: fixed;
            right: 20px;
            top: 20px;
            z-index: 1000;
            background: #111827;
            color: #ffffff;
            padding: 12px 16px;
            border-radius: 10px;
            font-size: 13px;
            opacity: 0.95;
            display: none;
        }

        .ui-notification.visible {
            display: block;
        }

        .ui-notification.success {
            background: #10b981;
        }

        .ui-notification.error {
            background: #ef4444;
        }

        /* New Dashboard Styles */
        .dashboard-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            margin-top: 0;
            margin-bottom: 0.5cm;
            gap: 16px;
        }

        .dashboard-title {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 220px;
            flex: 0 0 auto;
        }

        .dashboard-ai-search {
            flex: 1 1 460px;
            min-width: 320px;
            max-width: 100%;
            position: relative;
        }

        .ai-search-input-wrapper {
            position: relative;
            width: 100%;
            overflow: hidden;
        }

        .dashboard-ai-search-input {
            width: 100%;
            padding: 18px 56px 18px 18px;
            min-height: 48px;
            max-height: 180px;
            border: 1px solid rgba(255, 255, 255, 0.65);
            border-radius: 28px;
            font-size: 15px;
            color: #111827;
            background: rgba(255, 255, 255, 0.9);
            box-shadow: inset 0 1px 6px rgba(15, 23, 42, 0.08);
            transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
            backdrop-filter: blur(10px);
            resize: none;
            overflow-y: auto;
            line-height: 1.6;
            box-sizing: border-box;
            min-width: 0;
        }

        .dashboard-ai-search-input::placeholder {
            color: #6b7280;
            opacity: 1;
        }

        .dashboard-ai-search-input:focus {
            outline: none;
            border-color: rgba(59, 130, 246, 0.75);
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.12);
            background: rgba(255, 255, 255, 0.95);
        }

        .ai-search-action {
            position: absolute;
            top: 50%;
            transform: translateY(-50%);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: auto;
            height: auto;
            border: none !important;
            outline: none;
            box-shadow: none;
            border-radius: 0;
            background: transparent;
            color: #1f2937;
            cursor: pointer;
            font-size: 18px;
            padding: 0;
            transition: color 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
            backdrop-filter: none;
        }

        .ai-search-action:hover,
        .ai-search-action:focus {
            background: transparent;
            box-shadow: none;
        }

        .ai-search-action-voice {
            right: calc(10px + 0.5cm);
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
            padding: 0;
            width: auto;
            height: auto;
            border-radius: 0;
        }

        .ai-search-action-voice.speaking {
            color: #dc2626;
            background: rgba(254, 202, 202, 0.25);
            box-shadow: 0 0 0 8px rgba(220, 38, 38, 0.16);
        }

        .ai-search-response {
            position: absolute;
            top: calc(100% + 14px);
            right: 0;
            width: min(520px, 100%);
            background: rgba(255, 255, 255, 0.98);
            border: 1px solid #e5e7eb;
            border-radius: 22px;
            padding: 16px 18px;
            box-shadow: 0 28px 70px rgba(15, 23, 42, 0.12);
            color: #111827;
            line-height: 1.65;
            font-size: 14px;
            white-space: pre-wrap;
            z-index: 50;
            max-height: 420px; /* limit height to keep UI tidy */
            overflow: auto;    /* make content scrollable when large */
        }

        .ai-response-body {
            white-space: pre-wrap;
            word-break: break-word;
        }

        .ai-search-response::before {
            content: '';
            position: absolute;
            top: -10px;
            right: 28px;
            border-width: 0 10px 10px 10px;
            border-style: solid;
            border-color: transparent transparent rgba(255, 255, 255, 0.98) transparent;
        }

        .ai-search-response.hidden {
            display: none;
        }

        .lead-name-cell {
            position: relative;
        }

        .lead-form-trigger {
            margin-left: 6px;
            border: none;
            background: transparent;
            cursor: pointer;
            color: #2563eb;
            font-size: 0.95rem;
            line-height: 1;
            padding: 0 4px;
            border-radius: 999px;
        }

        .lead-form-trigger {
            margin-left: 6px;
            border: none;
            background: transparent;
            cursor: pointer;
            color: #2563eb;
            font-size: 0.95rem;
            line-height: 1;
            padding: 0 4px;
            border-radius: 999px;
        }

        .lead-form-trigger:hover {
            background: rgba(37, 99, 235, 0.1);
        }

        .lead-profile-link {
            margin-left: 6px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 28px;
            min-height: 28px;
            border-radius: 999px;
            background: rgba(37, 99, 235, 0.08);
            color: #2563eb;
            text-decoration: none;
            padding: 0 8px;
            font-size: 0.95rem;
            transition: background 0.2s ease, transform 0.2s ease;
        }

        .lead-profile-link:hover {
            background: rgba(37, 99, 235, 0.16);
            transform: translateY(-1px);
        }

        .lead-profile-button {
            margin-left: 5px;
            border: none;
            background: none;
            color: #93c5fd;
            border-radius: 4px;
            padding: 0 2px;
            cursor: pointer;
            font-size: 0.82rem;
            line-height: 1;
            vertical-align: middle;
            transition: color 0.15s;
        }

        .lead-profile-button:hover {
            color: #2563eb;
        }

        .lead-msg-button {
            margin-left: 3px;
            border: none;
            background: none;
            color: #6ee7b7;
            border-radius: 4px;
            padding: 0 2px;
            cursor: pointer;
            font-size: 0.78rem;
            line-height: 1;
            vertical-align: middle;
            transition: color 0.15s;
        }
        .lead-msg-button:hover {
            color: #059669;
        }

        .profile-preview-overlay {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.7);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            padding: 20px;
        }

        .profile-preview-overlay.open {
            display: flex;
        }

        .profile-preview-modal {
            width: min(1240px, 100%);
            max-height: min(92vh, 980px);
            background: #ffffff;
            border-radius: 22px;
            overflow: hidden;
            box-shadow: 0 32px 80px rgba(15, 23, 42, 0.24);
            display: flex;
            flex-direction: column;
            min-height: 72vh;
        }

        .profile-preview-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 18px 22px;
            background: linear-gradient(135deg, #4f46e5, #2563eb);
            color: white;
        }

        .profile-preview-header h3 {
            margin: 0;
            font-size: 1rem;
            font-weight: 700;
        }

        .profile-preview-close {
            border: none;
            background: rgba(255,255,255,0.18);
            color: white;
            width: 36px;
            height: 36px;
            border-radius: 999px;
            cursor: pointer;
            font-size: 1.1rem;
            line-height: 1;
        }

        .profile-preview-iframe {
            width: 100%;
            border: none;
            flex-grow: 1;
            min-height: 0;
            background: #f8fafc;
        }

        .lead-form-bubble {
            position: absolute;
            top: calc(100% + 10px);
            left: 0;
            min-width: 300px;
            max-width: 360px;
            background: #ffffff;
            border: 1px solid rgba(148, 163, 184, 0.35);
            border-radius: 18px;
            box-shadow: 0 24px 50px rgba(15, 23, 42, 0.12);
            padding: 14px 16px;
            z-index: 220;
            color: #111827;
            font-size: 13px;
            line-height: 1.5;
            white-space: normal;
        }

        .lead-form-bubble::before {
            content: '';
            position: absolute;
            top: -8px;
            left: 20px;
            border-width: 0 8px 8px 8px;
            border-style: solid;
            border-color: transparent transparent #ffffff transparent;
        }

        .lead-form-bubble.hidden {
            display: none;
        }

        .lead-form-bubble h4 {
            margin: 0 0 10px;
            font-size: 14px;
            font-weight: 700;
        }

        .lead-form-bubble .lead-form-row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 8px;
        }

        .lead-form-bubble .lead-form-row span {
            display: inline-block;
            width: 45%;
            color: #374151;
        }

        .lead-form-bubble .lead-form-loading {
            color: #6b7280;
            font-size: 13px;
        }

        .lead-form-bubble .lead-form-source {
            margin-top: 10px;
            padding-top: 10px;
            border-top: 1px solid #e5e7eb;
            color: #475569;
            font-size: 12px;
        }
        
        .ai-search-response .ai-response-header {
            font-weight: 700;
            margin-bottom: 8px;
            color: #111827;
            font-size: 15px;
        }

        .ai-search-loading {
            color: #6b7280;
            font-size: 14px;
        }

        .dashboard-title {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 12px;
        }

        .dashboard-title h2 {
            font-size: 28px;
            font-weight: 700;
            margin: 0;
            color: #1f2937;
        }

        .dashboard-title p {
            font-size: 13px;
            color: #6b7280;
            margin: 4px 0 0 0;
        }

        .role-dropdown-wrapper {
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .role-dropdown-wrapper label {
            font-size: 12.5px;
            font-weight: 700;
            letter-spacing: 0.02em;
        }

        .dashboard-filters {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 10px;
        }

        .role-dropdown {
            padding: 10px 16px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            background: white;
            font-size: 14px;
            font-weight: 600;
            color: #1f2937;
            cursor: pointer;
            transition: all 0.2s ease;
            min-width: 180px;
        }

        .role-dropdown:hover {
            border-color: #9ca3af;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        }

        .role-dropdown:focus {
            outline: none;
            border-color: #3b82f6;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
        }

        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
            margin-bottom: 28px;
        }

        .show-carousel-wrapper {
            margin-bottom: 12px;
            position: relative;
            padding-bottom: 4px;
        }
        .show-carousel-wrapper::before,
        .show-carousel-wrapper::after {
            content: '';
            position: absolute;
            top: 0;
            bottom: 0;
            width: 48px;
            pointer-events: none;
            opacity: 0;
            transition: opacity .2s ease;
            z-index: 2;
        }
        .show-carousel-wrapper::before {
            left: 0;
            background: linear-gradient(90deg, rgba(99,102,241,.04), transparent);
        }
        .show-carousel-wrapper::after {
            right: 0;
            background: linear-gradient(270deg, rgba(99,102,241,.04), transparent);
        }
        .show-carousel-wrapper.scroll-hint-left::before  { opacity: 1; }
        .show-carousel-wrapper.scroll-hint-right::after  { opacity: 1; }

        .show-carousel {
            display: flex;
            gap: 16px;
            overflow-x: auto;
            padding: 10px 0 12px;
            scroll-snap-type: x proximity;
            -webkit-overflow-scrolling: touch;
            scrollbar-width: none; /* hidden when not hovering */
            scrollbar-color: rgba(99,102,241,0.55) rgba(226,232,240,0.3);
        }
        .show-carousel:hover {
            scrollbar-width: thin; /* reveal on hover (Firefox) */
        }

        .show-carousel::-webkit-scrollbar {
            height: 0; /* hidden when not hovering */
        }
        .show-carousel:hover::-webkit-scrollbar {
            height: 5px; /* reveal on hover (Chrome/Safari) */
        }

        .show-carousel::-webkit-scrollbar-track {
            background: rgba(226,232,240,0.35);
            border-radius: 99px;
            margin: 0 8px;
        }

        .show-carousel::-webkit-scrollbar-thumb {
            background: linear-gradient(90deg, #6366f1, #8b5cf6);
            border-radius: 99px;
        }

        .show-carousel::-webkit-scrollbar-thumb:hover {
            background: linear-gradient(90deg, #4f46e5, #7c3aed);
        }

        body.theme-dark .show-carousel:hover {
            scrollbar-color: rgba(139,92,246,0.65) rgba(30,27,75,0.4);
        }

        body.theme-dark .show-carousel::-webkit-scrollbar-track {
            background: rgba(30,27,75,0.4);
        }

        body.theme-warm .show-carousel:hover {
            scrollbar-color: rgba(245,158,11,0.6) rgba(254,243,199,0.35);
        }

        body.theme-warm .show-carousel::-webkit-scrollbar-thumb {
            background: linear-gradient(90deg, #f59e0b, #d97706);
        }

        @keyframes glowBorder {
            0%, 100% {
                box-shadow: 0 0 32px rgba(37, 99, 235, 0.16), 0 16px 32px rgba(15, 23, 42, 0.08);
                border-color: rgba(37, 99, 235, 0.35);
            }
            50% {
                box-shadow: 0 0 42px rgba(59, 130, 246, 0.28), 0 18px 34px rgba(15, 23, 42, 0.12);
                border-color: rgba(59, 130, 246, 0.55);
            }
        }

        .show-card {
            min-width: 220px;
            flex: 0 0 220px;
            border: 2px solid rgba(37, 99, 235, 0.35);
            border-radius: 18px;
            padding: 14px;
            background: rgba(255, 255, 255, 0.96);
            box-shadow: 0 14px 32px rgba(15, 23, 42, 0.06);
            cursor: pointer;
            text-align: left;
            scroll-snap-align: start;
            transition: transform 0.22s ease, box-shadow 0.22s ease, border-color 0.22s ease, background-color 0.22s ease;
            animation: glowBorder 3s ease-in-out infinite;
        }

        .show-card:hover {
            transform: translateY(-3px);
            background: rgba(255, 255, 255, 1);
            box-shadow: 0 22px 44px rgba(37, 99, 235, 0.18), 0 18px 28px rgba(15, 23, 42, 0.08);
            border-color: rgba(59, 130, 246, 0.75);
        }

        @keyframes upcomingFlash {
            0%, 100% {
                box-shadow: 0 0 32px rgba(22, 163, 74, 0.45), 0 16px 32px rgba(15, 23, 42, 0.08);
                border-color: #16a34a;
            }
            50% {
                box-shadow: 0 0 52px rgba(34, 197, 94, 0.65), inset 0 0 16px rgba(34, 197, 94, 0.15), 0 18px 34px rgba(15, 23, 42, 0.12);
                border-color: #22c55e;
            }
        }

        .show-card.upcoming {
            animation: upcomingFlash 0.8s ease-in-out infinite;
        }

        .show-card.selected {
            border-color: #e11d48;
            box-shadow: 0 0 28px rgba(232, 121, 249, 0.22), 0 14px 30px rgba(15, 23, 42, 0.1);
            background: linear-gradient(180deg, rgba(255,255,255,0.98) 0%, rgba(254, 242, 242, 0.98) 100%);
        }

        .show-card-header {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-bottom: 10px;
        }

        .show-card-title-link {
            font-size: 18px;
            font-weight: 900;
            color: var(--show-title-color, #111827);
            text-transform: uppercase;
            letter-spacing: 0.08em;
            text-decoration: none;
            line-height: 1.1;
            display: inline-block;
        }

        .show-card-title-link:hover {
            text-decoration: underline;
        }

        .show-card-date-row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: nowrap;
        }

        .show-card-date {
            font-size: 12px;
            color: #475569;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        .show-card-countdown {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 12px;
            font-weight: 700;
            color: #dc2626;
            background: transparent;
            border-radius: 999px;
            padding: 0;
        }

        .show-card-countdown-label {
            white-space: nowrap;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', 'Courier New', monospace;
            background: rgba(220, 38, 38, 0.08);
            color: #dc2626;
            border-radius: 6px;
            padding: 2px 6px;
            letter-spacing: 0.02em;
        }

        .show-metric-confirmed .show-metric-value {
            color: #006400;
        }

        .show-metric-happy .show-metric-value {
            color: #9ACD32;
        }

        .show-metric-contact .show-metric-value {
            color: #DAA520;
        }

        .show-card-tag {
            font-size: 10px;
            font-weight: 800;
            color: #ffffff;
            background: #7c3aed;
            border-radius: 999px;
            padding: 6px 10px;
            white-space: nowrap;
            text-shadow: 0 0 8px rgba(255,255,255,0.18);
        }

        .show-card-venue {
            margin-top: 14px;
            font-size: 11px;
            color: #475569;
            line-height: 1.5;
            display: flex;
            justify-content: space-between;
            gap: 8px;
        }

        .show-card-venue a {
            color: #7c3aed;
            font-weight: 700;
            text-decoration: none;
        }

        .show-metrics {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            margin-top: 12px;
        }

        .show-metric {
            flex: 1;
            display: flex;
            justify-content: center;
            align-items: center;
            min-width: 0;
            padding: 0;
            background: transparent;
            border: none;
        }

        .show-metric-value {
            font-size: 32px;
            font-weight: 900;
            line-height: 1;
            color: #111827;
        }

        .metric-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            border-left: 4px solid #667eea;
            transition: all 0.2s ease;
            position: relative;
            overflow: hidden;
        }

        .metric-card:hover {
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.12);
            transform: translateY(-2px);
        }

        .metric-card.action-required {
            border-left-color: #f59e0b;
        }

        .metric-card.nurturing {
            border-left-color: #10b981;
        }

        .metric-card.confirmed {
            border-left-color: #198754;
        }

        .metric-label {
            font-size: 12px;
            color: #6b7280;
            text-transform: uppercase;
            font-weight: 700;
            letter-spacing: 0.5px;
            margin-bottom: 10px;
        }

        .metric-value {
            font-size: 42px;
            font-weight: 700;
            color: #0f172a;
            margin: 0;
            position: relative;
            display: inline-block;
            overflow: hidden;
            isolation: isolate;
            z-index: 3;
        }

        .metric-value::after {
            content: '';
            position: absolute;
            top: -20%;
            left: -240%;
            width: 80%;
            height: 200%;
            background: linear-gradient(120deg, transparent 0%, rgba(255,255,255,1) 40%, rgba(255,255,255,0.98) 48%, rgba(255,255,255,0.85) 54%, transparent 100%);
            transform: skewX(-16deg);
            opacity: 0;
            filter: none;
            mix-blend-mode: normal;
            z-index: 8;
            animation: valueSheen 10s cubic-bezier(.3,.0,.2,1) infinite;
            pointer-events: none;
        }

        .metrics-grid .metric-card .metric-value::after { animation-delay: 0s; }

        /* Stronger continuous blue sweep across metric cards (Safari-friendly)
           - wider gradient, higher opacity, no mix-blend-mode to improve Safari visibility
           - continuous animation at medium speed (~2.6s) with -webkit prefixes
        */
        .metric-card {
            z-index: 0;
            position: relative;
            overflow: hidden;
        }

        .metric-card > :not(.metric-wave) {
            position: relative;
            z-index: 2;
        }

        /* Card-level green sheen (keeps metric number sheen intact) */
        .metric-card::before {
            content: '';
            position: absolute;
            left: -140%;
            top: -20%;
            width: 160%;
            height: 140%;
            background: linear-gradient(90deg,
                transparent 0%,
                rgba(16,185,129,0.20) 24%,
                rgba(16,185,129,0.18) 34%,
                rgba(16,185,129,0.15) 50%,
                rgba(16,185,129,0.11) 66%,
                rgba(16,185,129,0.07) 80%,
                transparent 100%);
            pointer-events: none;
            opacity: 0.28;
            filter: blur(2px);
            will-change: transform, opacity;
            animation: metricCardSheen 4.5s ease-in-out infinite;
            z-index: 1;
        }

        .metric-wave {
            display: block;
            position: absolute;
            left: -140%;
            top: 0;
            width: 140%;
            height: 100%;
            background: transparent;
            pointer-events: none;
        }

        .metric-card .metric-wave { animation-delay: 0s; }

        @keyframes metricSweep {
            0% { transform: translate3d(-120%, 0, 0); opacity: 0; }
            20% { opacity: 0.75; }
            50% { transform: translate3d(120%, 0, 0); opacity: 0.75; }
            100% { transform: translate3d(240%, 0, 0); opacity: 0; }
        }
        @-webkit-keyframes metricSweep {
            0% { -webkit-transform: translate3d(-120%, 0, 0); opacity: 0; }
            20% { opacity: 0.75; }
            50% { -webkit-transform: translate3d(120%, 0, 0); opacity: 0.75; }
            100% { -webkit-transform: translate3d(240%, 0, 0); opacity: 0; }
        }

        @keyframes valueSheen {
            0% { transform: translateX(-240%) skewX(-16deg); opacity: 0; }
            10% { opacity: 0.95; }
            15.5% { transform: translateX(220%) skewX(-16deg); opacity: 1; }
            17.5% { opacity: 0.95; }
            18% { transform: translateX(420%) skewX(-16deg); opacity: 0; }
            100% { transform: translateX(420%) skewX(-16deg); opacity: 0; }
        }

        @-webkit-keyframes valueSheen {
            0% { -webkit-transform: translateX(-240%) skewX(-16deg); opacity: 0; }
            10% { opacity: 0.95; }
            15.5% { -webkit-transform: translateX(220%) skewX(-16deg); opacity: 1; }
            17.5% { opacity: 0.95; }
            18% { -webkit-transform: translateX(420%) skewX(-16deg); opacity: 0; }
            100% { -webkit-transform: translateX(420%) skewX(-16deg); opacity: 0; }
        }

        @keyframes metricCardSheen {
            0% { transform: translateX(-120%); opacity: 0; }
            30% { opacity: 0; }
            42% { transform: translateX(-20%); opacity: 0.52; }
            52% { transform: translateX(120%); opacity: 0.52; }
            70% { opacity: 0.28; }
            88% { opacity: 0; }
            100% { transform: translateX(240%); opacity: 0; }
        }

        @-webkit-keyframes metricCardSheen {
            0% { -webkit-transform: translateX(-120%); opacity: 0; }
            30% { opacity: 0; }
            42% { -webkit-transform: translateX(-20%); opacity: 0.52; }
            52% { -webkit-transform: translateX(120%); opacity: 0.52; }
            70% { opacity: 0.28; }
            88% { opacity: 0; }
            100% { -webkit-transform: translateX(240%); opacity: 0; }
        }

        /* Show carousel diagonal sheen */
        .show-card {
            position: relative;
            overflow: hidden;
        }

        .show-card::before {
            content: '';
            position: absolute;
            left: -240%;
            top: 0;
            width: 180%;
            height: 100%;
            background: linear-gradient(120deg,
                transparent 0%,
                rgba(255,255,255,1) 40%,
                rgba(255,255,255,0.98) 48%,
                rgba(255,255,255,0.85) 54%,
                transparent 100%);
            transform: skewX(-16deg);
            pointer-events: none;
            opacity: 0;
            filter: blur(1px);
            will-change: transform;
            animation: valueSheen 8.2s cubic-bezier(.3,.0,.2,1) infinite;
            -webkit-animation: valueSheen 8.2s cubic-bezier(.3,.0,.2,1) infinite;
            z-index: 1;
        }

        .show-wave {
            position: absolute;
            left: -240%;
            top: 0;
            width: 180%;
            height: 100%;
            background: linear-gradient(120deg,
                transparent 0%,
                rgba(255,255,255,1) 40%,
                rgba(255,255,255,0.98) 48%,
                rgba(255,255,255,0.85) 54%,
                transparent 100%);
            transform: skewX(-16deg);
            pointer-events: none;
            opacity: 0;
            filter: blur(1px);
            will-change: transform;
            animation: valueSheen 8.2s cubic-bezier(.3,.0,.2,1) infinite;
            -webkit-animation: valueSheen 8.2s cubic-bezier(.3,.0,.2,1) infinite;
            z-index: 1;
            display: block;
        }

        @keyframes diagonalSheenGold {
            0%, 100% { transform: translate3d(0, 0, 0); }
            50% { transform: translate3d(170%, -170%, 0); }
        }
        @-webkit-keyframes diagonalSheenGold {
            0%, 100% { -webkit-transform: translate3d(0, 0, 0); }
            50% { -webkit-transform: translate3d(170%, -170%, 0); }
        }

        .metric-description {
            font-size: 12px;
            color: #6b7280;
            margin-top: 8px;
        }

        .zones-container {
            display: grid;
            grid-template-columns: 1fr;
            gap: 24px;
            margin-bottom: 28px;
        }

        .zone-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            transition: all 0.2s ease;
        }

        .zone-card:hover {
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.12);
        }

        .zone-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
            gap: 12px;
        }

        .zone-title {
            font-size: 16px;
            font-weight: 700;
            color: #1f2937;
            margin: 0;
        }

        .zone-dropdown {
            padding: 8px 12px;
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            background: white;
            font-size: 12px;
            font-weight: 600;
            color: #4b5563;
            cursor: pointer;
            transition: all 0.2s ease;
            min-width: 140px;
        }

        .zone-dropdown:hover {
            border-color: #d1d5db;
            background: #f9fafb;
        }

        .charts-wrapper {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 24px;
            margin-bottom: 28px;
        }

        .chart-container {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            min-height: 340px;
        }

        .chart-container h3 {
            font-size: 16px;
            font-weight: 700;
            margin: 0 0 16px 0;
            color: #1f2937;
        }

        .chart-canvas-wrapper {
            position: relative;
            height: 280px;
            width: 100%;
        }

        .dashboard-tab-section {
            margin-bottom: 28px;
        }

        .dashboard-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 20px;
        }

        .dashboard-tab {
            flex: 1 1 0;
            min-width: 120px;
            padding: 14px 18px;
            border-radius: 999px;
            border: 1px solid #e5e7eb;
            background: #f8fafc;
            color: #475569;
            font-size: 13px;
            font-weight: 700;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            transition: transform 0.18s ease, background-color 0.18s ease, border-color 0.18s ease, box-shadow 0.18s ease, color 0.18s ease;
            cursor: pointer;
        }

        .dashboard-tab:hover {
            transform: scale(1.02);
            background: #f1f5f9;
            border-color: #d1d5db;
        }

        .dashboard-filter-section {
            background: transparent;
            border: none;
            border-radius: 0;
            padding: 0;
            margin-bottom: 18px;
            box-shadow: none;
        }

        .dashboard-filter-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 12px;
        }

        .filter-category-pill {
            border: 1px solid #d1d5db;
            background: #ffffff;
            color: #1f2937;
            border-radius: 999px;
            padding: 10px 14px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.18s ease;
            flex: 1 1 130px;
            white-space: nowrap;
            text-align: center;
            min-width: 140px;
        }

        .filter-category-pill:hover {
            background: #f8fafc;
            border-color: #9ca3af;
        }

        .filter-category-pill.active {
            background: #2563eb;
            color: #ffffff;
            border-color: #2563eb;
            box-shadow: 0 10px 24px rgba(37, 99, 235, 0.16);
        }

        .filter-dropdown-wrapper {
            position: relative;
            width: 100%;
        }


        .filter-dropdown-panel {
            display: none;
            position: absolute;
            top: calc(100% + 8px);
            left: 0;
            width: min(360px, 100%);
            background: white;
            border: 1px solid #e5e7eb;
            border-radius: 16px;
            box-shadow: 0 16px 40px rgba(15, 23, 42, 0.08);
            padding: 14px;
            z-index: 10;
        }

        .filter-dropdown-panel.open {
            display: block;
        }

        .filter-dropdown-panel-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 12px;
            font-size: 14px;
            font-weight: 700;
            color: #111827;
        }

        .filter-dropdown-list {
            display: grid;
            gap: 10px;
            width: 100%;
            padding: 0;
        }

        .filter-option-pill {
            display: grid;
            grid-template-columns: auto 1fr;
            align-items: center;
            gap: 12px;
            width: 100%;
            padding: 12px 14px;
            border-radius: 14px;
            border: 1px solid #e5e7eb;
            background: #ffffff;
            color: #1f2937;
            font-size: 14px;
            cursor: pointer;
            transition: background-color 0.18s ease, border-color 0.18s ease;
        }

        .filter-option-pill:hover {
            background: #f8fafc;
            border-color: #d1d5db;
        }

        .filter-option-pill input.filter-option-checkbox {
            position: absolute;
            opacity: 0;
            pointer-events: none;
            width: 0;
            height: 0;
            margin: 0;
        }

        .filter-option-tick {
            width: 18px;
            min-width: 18px;
            text-align: center;
            font-size: 14px;
            color: #16a34a;
        }

        .filter-option-pill span {
            display: inline-block;
            pointer-events: none;
        }

        .filter-clear-btn {
            border: none;
            background: transparent;
            color: #2563eb;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            padding: 6px 10px;
        }

        .filter-clear-btn:hover {
            text-decoration: underline;
        }

        .filter-dropdown-list .filter-no-options {
            color: #64748b;
            font-size: 13px;
            width: 100%;
        }

        .filter-options-list {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            max-height: 140px;
            overflow-y: auto;
            padding-right: 4px;
        }

        .filter-options-list::-webkit-scrollbar {
            width: 6px;
        }

        .filter-options-list::-webkit-scrollbar-thumb {
            background: rgba(148, 163, 184, 0.6);
            border-radius: 999px;
        }

        .filter-options-list::-webkit-scrollbar-track {
            background: transparent;
        }

        .filter-options-list .filter-option-pill {
            margin-bottom: 0;
        }

        .filter-options-panel .filter-no-options {
            color: #64748b;
            font-size: 13px;
        }

        .dashboard-tab:hover {
            transform: scale(1.02);
            background: #f1f5f9;
            border-color: #d1d5db;
        }

        .dashboard-tab.active {
            background: white;
            color: #111827;
            border-color: #3b82f6;
            box-shadow: 0 16px 30px rgba(59, 130, 246, 0.12);
        }

        .dashboard-tab:focus-visible {
            outline: 3px solid rgba(59, 130, 246, 0.35);
            outline-offset: 3px;
        }

        .dashboard-tab-panels {
            display: block;
        }

        .dashboard-tab-panel {
            display: none;
        }

        .dashboard-tab-panel.active {
            display: block;
        }

        @media (max-width: 900px) {
            .dashboard-tabs {
                justify-content: stretch;
            }

            .dashboard-tab {
                flex: 1 1 calc(50% - 12px);
            }
        }

        @media (max-width: 640px) {
            .dashboard-tab {
                flex: 1 1 100%;
            }
        }

        .table-container {
            background: white;
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            overflow: hidden;
            margin-bottom: 28px;
        }

        /* ══════════════════════════════════════════════════════
           USER PROFILE DRAWER  (v2 — stylish)
        ══════════════════════════════════════════════════════ */
        .profile-drawer-backdrop {
            position: fixed; inset: 0;
            background: rgba(6,9,30,.45);
            backdrop-filter: blur(6px);
            z-index: 10100; opacity: 0; pointer-events: none;
            transition: opacity .3s ease;
        }
        .profile-drawer-backdrop.open { opacity: 1; pointer-events: all; }

        .profile-drawer {
            position: fixed; top: 0; right: 0; bottom: 0;
            width: 460px; max-width: 100vw;
            background: rgba(246,247,255,0.82);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            box-shadow: -12px 0 60px rgba(0,0,0,.22);
            z-index: 10101;
            display: flex; flex-direction: column;
            transform: translateX(100%);
            transition: transform .35s cubic-bezier(.4,0,.2,1);
            border-radius: 20px 0 0 20px;
            overflow: hidden;
        }
        .profile-drawer.open { transform: translateX(0); }

        /* ── Drawer header ── */
        .profile-drawer-header {
            flex-shrink: 0;
            display: flex; align-items: center; justify-content: space-between;
            padding: 18px 22px 16px;
            border-bottom: 1px solid rgba(237,233,254,0.45);
            background: transparent;
        }
        .profile-drawer-title {
            font-size: 16px; font-weight: 700; color: #1e1b4b;
            letter-spacing: -.01em;
        }
        .profile-drawer-title-sub {
            font-size: 12px; font-weight: 400; color: #9ca3af; display: block; margin-top: 1px;
        }
        .profile-drawer-close {
            width: 32px; height: 32px; border-radius: 8px;
            border: 1.5px solid #e5e7eb; background: #f9fafb;
            color: #6b7280; font-size: 14px; cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            transition: background .15s, color .15s, border-color .15s;
        }
        .profile-drawer-close:hover { background: #fee2e2; border-color: #fca5a5; color: #dc2626; }

        /* ── Photo section ── */
        .profile-photo-section {
            flex-shrink: 0;
            display: flex; flex-direction: column; align-items: center; gap: 12px;
            padding: 24px 22px 20px;
            border-bottom: 1px solid rgba(237,233,254,0.45);
            background: transparent;
        }
        .profile-photo-ring {
            width: 88px; height: 88px; border-radius: 50%;
            background: linear-gradient(135deg,#818cf8,#c084fc);
            display: flex; align-items: center; justify-content: center;
            overflow: hidden; position: relative;
            box-shadow: 0 0 0 4px #ede9fe, 0 4px 20px rgba(99,102,241,.22);
            cursor: pointer;
            transition: box-shadow .2s;
        }
        .profile-photo-ring:hover { box-shadow: 0 0 0 5px #ddd6fe, 0 6px 24px rgba(99,102,241,.3); }
        .profile-photo-ring-overlay {
            position: absolute; inset: 0; border-radius: 50%;
            background: rgba(0,0,0,.4);
            display: flex; align-items: center; justify-content: center;
            opacity: 0; transition: opacity .2s; font-size: 20px; color: #fff;
            pointer-events: none;
        }
        .profile-photo-ring:hover .profile-photo-ring-overlay { opacity: 1; }
        .profile-photo-initials {
            font-size: 30px; font-weight: 800; color: #fff;
            display: flex; align-items: center; justify-content: center;
            width: 100%; height: 100%; user-select: none; letter-spacing: -.02em;
        }
        #profilePhotoImg { width:100%; height:100%; object-fit:cover; border-radius:50%; display:none; }
        .profile-photo-btns {
            display: flex; gap: 7px; flex-wrap: wrap; justify-content: center;
        }
        .profile-photo-upload-btn {
            padding: 5px 12px;
            background: #f5f3ff; color: #6d28d9;
            border: 1.5px solid #ddd6fe; border-radius: 7px;
            font-size: 12px; font-weight: 600; cursor: pointer;
            transition: background .15s, border-color .15s;
        }
        .profile-photo-upload-btn:hover { background: #ede9fe; border-color: #c4b5fd; }
        .profile-avatar-pick-btn {
            padding: 5px 12px;
            background: #f0fdf4; color: #15803d;
            border: 1.5px solid #bbf7d0; border-radius: 7px;
            font-size: 12px; font-weight: 600; cursor: pointer;
            transition: background .15s, border-color .15s;
        }
        .profile-avatar-pick-btn:hover { background: #dcfce7; border-color: #86efac; }
        .profile-photo-remove-btn {
            padding: 5px 11px;
            background: #fff5f5; color: #dc2626;
            border: 1.5px solid #fecaca; border-radius: 7px;
            font-size: 12px; font-weight: 600; cursor: pointer;
            display: none; transition: background .15s;
        }
        .profile-photo-remove-btn:hover { background: #fee2e2; }
        .profile-photo-hint { font-size: 11px; color: #9ca3af; margin: 0; }

        /* ── Avatar picker panel ── */
        .profile-avatar-picker {
            display: none; flex-direction: column; gap: 10px;
            padding: 14px 22px 16px;
            background: transparent;
            border-bottom: 1px solid rgba(237,233,254,0.45);
        }
        .profile-avatar-picker.open { display: flex; }
        .profile-avatar-picker-title {
            font-size: 10.5px; font-weight: 700; letter-spacing: .07em;
            text-transform: uppercase; color: #6366f1;
        }
        .profile-avatar-grid {
            display: grid; grid-template-columns: repeat(6,1fr); gap: 8px;
        }
        .av-item {
            width: 48px; height: 48px; border-radius: 50%;
            border: 2px solid #e5e7eb;
            cursor: pointer; overflow: hidden;
            transition: transform .18s, border-color .18s, box-shadow .18s;
            display: flex; align-items: center; justify-content: center;
        }
        .av-item:hover { transform: scale(1.13); border-color: #a5b4fc; box-shadow: 0 3px 12px rgba(99,102,241,.25); }
        .av-item.selected { border-color: #6366f1; box-shadow: 0 0 0 3px rgba(99,102,241,.25); transform: scale(1.1); }

        /* Avatar animation keyframes */
        @keyframes av-float  { 0%,100%{transform:translateY(0)} 50%{transform:translateY(-5px)} }
        @keyframes av-pulse  { 0%,100%{transform:scale(1)}      50%{transform:scale(1.08)} }
        @keyframes av-sway   { 0%,100%{transform:rotate(-6deg)} 50%{transform:rotate(6deg)} }
        @keyframes av-bounce { 0%,100%{transform:translateY(0)} 40%{transform:translateY(-7px)} 60%{transform:translateY(-3px)} }
        @keyframes av-spin   { from{transform:rotate(0deg)} to{transform:rotate(360deg)} }
        @keyframes av-wave   { 0%,100%{transform:scaleX(1)} 50%{transform:scaleX(-1)} }

        .av-anim-float  { animation: av-float  3s ease-in-out infinite; }
        .av-anim-pulse  { animation: av-pulse  2s ease-in-out infinite; }
        .av-anim-sway   { animation: av-sway   2.5s ease-in-out infinite; }
        .av-anim-bounce { animation: av-bounce 1.8s ease-in-out infinite; }
        .av-anim-spin   { animation: av-spin   6s linear infinite; }
        .av-anim-wave   { animation: av-wave   2s ease-in-out infinite; }

        /* ── Scrollable body ── */
        .profile-drawer-body {
            flex: 1; overflow-y: auto;
            padding: 20px 24px 8px;
            background: transparent;
            scrollbar-width: thin;
            scrollbar-color: rgba(99,102,241,.3) transparent;
        }
        .profile-drawer-body::-webkit-scrollbar { width: 4px; }
        .profile-drawer-body::-webkit-scrollbar-thumb { background: rgba(99,102,241,.4); border-radius: 99px; }

        /* ── Section cards ── */
        .profile-section-card {
            background: rgba(255,255,255,0.22);
            border-radius: 14px;
            border: 1px solid rgba(237,233,254,0.45);
            padding: 16px 18px;
            margin-bottom: 14px;
            box-shadow: 0 1px 8px rgba(99,102,241,.06);
        }
        .profile-section-label {
            display: flex; align-items: center; gap: 7px;
            font-size: 10.5px; font-weight: 800;
            letter-spacing: .09em; text-transform: uppercase;
            color: #6366f1; margin-bottom: 14px;
        }
        .profile-section-label::after {
            content: ''; flex: 1; height: 1px;
            background: linear-gradient(90deg,#e0e7ff,transparent);
        }
        .profile-section-icon { font-size: 13px; }

        /* Rows & fields */
        .profile-row { display: flex; flex-direction: column; gap: 12px; margin-bottom: 0; }
        .profile-row + .profile-row { margin-top: 12px; }
        .profile-row--2col { flex-direction: row; gap: 12px; }
        .profile-row--2col .profile-field { flex: 1; min-width: 0; }
        .profile-field { display: flex; flex-direction: column; gap: 5px; }
        .profile-field--half { flex: 0 0 calc(50% - 6px); }

        .profile-label {
            font-size: 11.5px; font-weight: 700; color: #4b5563;
            display: flex; align-items: center; gap: 4px;
        }
        .profile-label-icon { font-size: 11px; }
        .profile-hint { font-weight: 400; color: #9ca3af; }

        .profile-input-wrap { position: relative; }
        .profile-input {
            width: 100%; padding: 9px 12px 9px 34px;
            border: 1.5px solid rgba(229,231,235,0.8); border-radius: 9px;
            font-size: 13px; color: #111827;
            background: rgba(255,255,255,0.65);
            transition: border-color .15s, box-shadow .15s, background .15s;
            outline: none; box-sizing: border-box;
        }
        .profile-input:focus {
            border-color: #6366f1; background: rgba(255,255,255,0.9);
            box-shadow: 0 0 0 3px rgba(99,102,241,.13);
        }
        .profile-input--no-icon { padding-left: 12px; }
        .profile-input-icon {
            position: absolute; left: 10px; top: 50%;
            transform: translateY(-50%); font-size: 13px;
            pointer-events: none; color: #9ca3af;
        }
        .profile-textarea { resize: vertical; min-height: 88px; font-family: inherit; line-height: 1.55; padding-top: 9px; }
        .profile-input-wrap--textarea .profile-input-icon { top: 12px; transform: none; }
        select.profile-input { padding-left: 34px; appearance: none; cursor: pointer; }

        /* Character counter */
        .profile-bio-counter { font-size: 10.5px; color: #9ca3af; text-align: right; margin-top: 3px; }

        /* ── Footer ── */
        .profile-drawer-footer {
            padding: 14px 24px;
            border-top: 1px solid rgba(237,233,254,0.45);
            display: flex; justify-content: space-between; align-items: center;
            flex-shrink: 0; background: transparent;
        }
        .profile-footer-hint { font-size: 11px; color: #9ca3af; }
        .profile-footer-btns { display: flex; gap: 10px; }
        .profile-cancel-btn {
            padding: 9px 20px;
            border: 1.5px solid #e5e7eb; background: #f8fafc;
            border-radius: 9px; font-size: 13px; font-weight: 600;
            color: #374151; cursor: pointer; transition: background .15s;
        }
        .profile-cancel-btn:hover { background: #f1f5f9; border-color: #d1d5db; }
        .profile-save-btn {
            padding: 9px 22px;
            background: linear-gradient(135deg,#6366f1,#8b5cf6);
            color: #fff; border: none; border-radius: 9px;
            font-size: 13px; font-weight: 700; cursor: pointer;
            transition: opacity .15s, box-shadow .15s;
            box-shadow: 0 3px 10px rgba(99,102,241,.35);
        }
        .profile-save-btn:hover { opacity: .92; box-shadow: 0 5px 18px rgba(99,102,241,.45); }
        .profile-save-btn:disabled { opacity: .55; cursor: not-allowed; }

        @media (max-width: 480px) {
            .profile-drawer { width: 100vw; border-radius: 0; }
            .profile-row--2col { flex-direction: column; }
            .profile-field--half { flex: unset; }
            .profile-avatar-grid { grid-template-columns: repeat(5,1fr); }
        }

        /* ── Stylish table scroll wrapper ── */
        .table-scroll-wrap {
            overflow-x: auto;
            overflow-y: visible;
            position: relative;
            /* Firefox */
            scrollbar-width: thin;
            scrollbar-color: transparent transparent;
            transition: scrollbar-color .25s ease;
        }
        .table-scroll-wrap:hover {
            scrollbar-color: rgba(99,102,241,.6) rgba(226,232,240,.25);
        }
        /* Chrome / Safari / Edge */
        .table-scroll-wrap::-webkit-scrollbar {
            height: 5px;
        }
        .table-scroll-wrap::-webkit-scrollbar-track {
            background: transparent;
            border-radius: 99px;
        }
        .table-scroll-wrap::-webkit-scrollbar-thumb {
            background: transparent;
            border-radius: 99px;
            transition: background .25s ease;
        }
        .table-scroll-wrap:hover::-webkit-scrollbar-thumb {
            background: linear-gradient(90deg, #6366f1, #8b5cf6, #a78bfa);
        }
        .table-scroll-wrap::-webkit-scrollbar-thumb:hover {
            background: linear-gradient(90deg, #4f46e5, #7c3aed);
        }

        /* Edge-hover auto-scroll zones (visual indicators) */
        .table-scroll-wrap::before,
        .table-scroll-wrap::after {
            content: '';
            position: absolute;
            top: 0;
            bottom: 0;
            width: 36px;
            pointer-events: none;
            opacity: 0;
            transition: opacity .2s ease;
            z-index: 2;
        }
        .table-scroll-wrap::before {
            left: 0;
            background: linear-gradient(90deg, rgba(99,102,241,.04), transparent);
        }
        .table-scroll-wrap::after {
            right: 0;
            background: linear-gradient(270deg, rgba(99,102,241,.04), transparent);
        }
        .table-scroll-wrap.scroll-hint-left::before  { opacity: 1; }
        .table-scroll-wrap.scroll-hint-right::after  { opacity: 1; }

        .table-toolbar {
            padding: 16px 20px;
            background: #f8fafc;
            border-bottom: 1px solid #e5e7eb;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        .search-wrapper {
            display: flex;
            gap: 8px;
            flex: 1;
            min-width: 200px;
        }

        .search-input {
            flex: 1;
            padding: 10px 14px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 13px;
            transition: all 0.2s ease;
        }

        .search-input:focus {
            outline: none;
            border-color: #3b82f6;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
        }

        .status-filter {
            padding: 10px 12px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 13px;
            background: white;
            transition: all 0.2s ease;
        }

        .status-filter:hover {
            border-color: #9ca3af;
        }

        .followup-range-picker {
            position: relative;
            display: flex;
            align-items: center;
            gap: 0;
        }

        .followup-emoji-btn {
            width: 40px;
            height: 40px;
            border: 1px solid #d1d5db;
            border-radius: 12px;
            background: white;
            font-size: 20px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.2s ease;
            padding: 0;
        }

        .followup-emoji-btn:hover,
        .followup-emoji-btn:focus {
            outline: none;
            border-color: #3b82f6;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.12);
        }

        .undo-action-btn { font-size: 13px !important; width: auto !important; min-width: 40px; padding: 0 8px !important; gap: 3px; }
        .undo-action-btn:disabled { opacity: 0.38; cursor: not-allowed; }
        .undo-action-btn:not(:disabled) { color: #7c3aed; border-color: #7c3aed; background: #faf5ff; }
        .undo-action-btn:not(:disabled):hover { background: #ede9fe; box-shadow: 0 0 0 3px rgba(124,58,237,0.12); }

        #deleteModeBtn.delete-mode-active {
            background: #fef2f2;
            border-color: #ef4444;
            color: #ef4444;
            box-shadow: 0 0 0 3px rgba(239,68,68,.15);
        }
        #deleteActionBar {
            position: fixed;
            bottom: 28px;
            left: 50%;
            transform: translateX(-50%);
            background: #1e293b;
            color: #fff;
            border-radius: 14px;
            padding: 12px 22px;
            display: flex;
            align-items: center;
            gap: 14px;
            z-index: 9998;
            box-shadow: 0 8px 32px rgba(0,0,0,.35);
            font-size: 14px;
            font-weight: 500;
            animation: slideUpBar .22s ease;
        }
        @keyframes slideUpBar {
            from { transform: translateX(-50%) translateY(18px); opacity: 0; }
            to   { transform: translateX(-50%) translateY(0);    opacity: 1; }
        }
        #deleteActionBar .del-count { font-weight: 700; color: #f87171; }
        #deleteActionBar .del-confirm-btn {
            background: #ef4444;
            color: #fff;
            border: none;
            border-radius: 8px;
            padding: 7px 18px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: background .15s;
        }
        #deleteActionBar .del-confirm-btn:hover { background: #dc2626; }
        #deleteActionBar .del-cancel-btn {
            background: rgba(255,255,255,.1);
            color: #e2e8f0;
            border: 1px solid rgba(255,255,255,.2);
            border-radius: 8px;
            padding: 7px 14px;
            font-size: 14px;
            cursor: pointer;
        }
        td.select-col { text-align: center; padding: 4px 6px !important; }
        th.select-col, td.select-col { width: 36px; min-width: 36px; }

        .followup-calendar-overlay {
            position: absolute;
            top: calc(100% + 12px);
            left: 0;
            z-index: 50;
            background: white;
            border: 1px solid #d1d5db;
            border-radius: 12px;
            box-shadow: 0 20px 50px rgba(15, 23, 42, 0.15);
            padding: 16px;
            min-width: 340px;
            max-height: 70vh;
            overflow: auto;
        }

        .calendar-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
            gap: 8px;
        }

        .calendar-nav {
            width: 32px;
            height: 32px;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            background: white;
            cursor: pointer;
            font-size: 16px;
            transition: all 0.2s ease;
        }

        .calendar-nav:hover {
            background: #f3f4f6;
            border-color: #d1d5db;
        }

        .calendar-month-year {
            font-weight: 600;
            font-size: 14px;
            color: #1f2937;
            flex: 1;
            text-align: center;
            min-width: 180px;
        }

        .calendar-weekdays {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 4px;
            margin-bottom: 8px;
            text-align: center;
        }

        .calendar-weekdays div {
            font-size: 11px;
            font-weight: 600;
            color: #6b7280;
            padding: 4px 0;
        }

        .calendar-days {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 4px;
            margin-bottom: 16px;
        }

        .calendar-day {
            aspect-ratio: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            font-size: 13px;
            cursor: pointer;
            border: 1px solid transparent;
            background: white;
            transition: all 0.2s ease;
            color: #1f2937;
        }

        .calendar-day:not(.empty):hover {
            background: #f3f4f6;
            border-color: #d1d5db;
        }

        .calendar-day.empty {
            color: #d1d5db;
            cursor: default;
        }

        .calendar-day.other-month {
            color: #d1d5db;
        }

        .calendar-day.start-date {
            background: #3b82f6;
            color: white;
            font-weight: 600;
        }

        .calendar-day.end-date {
            background: #3b82f6;
            color: white;
            font-weight: 600;
        }

        .calendar-day.in-range {
            background: #dbeafe;
            color: #1f2937;
        }

        .calendar-day.today {
            border-color: #3b82f6;
            font-weight: 600;
        }

        .calendar-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-top: 12px;
            border-top: 1px solid #e5e7eb;
        }

        .selected-range {
            font-size: 12px;
            color: #475569;
            font-weight: 500;
            flex: 1;
        }

        .calendar-clear-btn {
            padding: 6px 12px;
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            background: white;
            color: #374151;
            cursor: pointer;
            font-size: 12px;
            transition: all 0.2s ease;
        }

        .calendar-clear-btn:hover {
            background: #f3f4f6;
            border-color: #d1d5db;
        }

        .followup-range-overlay {
            position: absolute;
            top: calc(100% + 8px);
            left: 0;
            z-index: 50;
            display: flex;
            gap: 8px;
            align-items: center;
            padding: 12px;
            background: white;
            border: 1px solid #d1d5db;
            border-radius: 10px;
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.12);
            min-width: 320px;
            white-space: nowrap;
        }

        .followup-range-overlay label {
            display: flex;
            flex-direction: column;
            font-size: 11px;
            color: #475569;
            font-weight: 600;
        }

        .followup-range-overlay input[type="date"] {
            margin-top: 6px;
            padding: 8px 10px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 13px;
            min-width: 144px;
        }

        .followup-range-overlay button {
            padding: 10px 14px;
            border: 1px solid transparent;
            border-radius: 8px;
            background: #2563eb;
            color: white;
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            white-space: nowrap;
        }

        .followup-range-overlay .clear-range-btn {
            background: #e2e8f0;
            color: #1f2937;
            border-color: #cbd5e1;
        }

        .status-dropdown {
            width: 100%;
            min-width: 0;
            border: 1px solid #ddd;
            border-radius: 4px;
            padding: 6px 8px;
            background: white;
            font: inherit;
            color: inherit;
            box-sizing: border-box;
        }

        .status-dropdown option[value="fresh"],
        .status-dropdown option[value="followup initiated"] {
            background-color: #ffffff;
            color: #000;
        }

        .status-dropdown option[value="discussion in progress"],
        .status-dropdown option[value="contact initiated"] {
            background-color: #fff2cc;
            color: #000;
        }

        .status-dropdown option[value="quotation sent"],
        .status-dropdown option[value="happy to proceed"] {
            background-color: #d9ead3;
            color: #000;
        }

        .status-dropdown option[value="deal confirmed"],
        .status-dropdown option[value="confirmed"] {
            background-color: #16a34a;
            color: #fff;
        }

        .status-dropdown option[value="not interested"] {
            background-color: #ef4444;
            color: #fff;
        }

        .status-dropdown option[value="duplicate entry"],
        .status-dropdown option[value="duplicate"] {
            background-color: #64748b;
            color: #fff;
        }

        /* Row color classes for server-generated rows (fallback) */
        table tbody tr[data-color="not-available"] { background-color: #fecaca; }
        table tbody tr[data-color="not-interested"] { background-color: #7f1d1d; color: #fff; }
        table tbody tr[data-color="duplicate-entry"] { background-color: #9ca3af; }
        table tbody tr[data-color="contact-initiated"] { background-color: #fef08a; }
        table tbody tr[data-color="happy-to-proceed"] { background-color: #bbf7d0; }
        table tbody tr[data-color="confirmed"] { background-color: #16a34a; color: #fff; }

        .status-filter:hover {
            border-color: #9ca3af;
        }

        .add-lead-btn {
            padding: 10px 18px;
            background: #667eea;
            color: white;
            border: none;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s ease;
            white-space: nowrap;
        }

        .add-lead-btn:hover {
            background: #5568d3;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(102, 126, 234, 0.3);
        }

        .leads-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }

        .leads-table thead {
            background: #f1f5f9;
            position: sticky;
            top: 0;
            z-index: 10;
        }

        .leads-table th {
            padding: 14px 16px;
            text-align: left;
            font-weight: 600;
            color: #374151;
            border-bottom: 2px solid #cbd5e1;
            white-space: nowrap;
        }

        .leads-table tbody tr {
            border-bottom: 1px solid rgba(226,232,240,.7);
            transition: background .15s;
        }

        .leads-table tbody tr:hover {
            box-shadow: inset 0 0 0 2px rgba(102,126,234,0.1);
        }

        .leads-table td {
            padding: 14px 16px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .leads-table td[contenteditable="true"] {
            cursor: text;
        }

        .leads-table td[contenteditable="true"]:focus {
            outline: 2px solid rgba(102, 126, 234, 0.35);
            outline-offset: -2px;
            overflow: visible;
            white-space: pre-wrap;
            position: relative;
            z-index: 2;
        }

        .date-picker-cell {
            position: relative;
            white-space: nowrap;
            min-width: 140px;
            cursor: pointer;
        }
        .date-picker-cell input[type="date"] {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            opacity: 0;
            cursor: pointer;
            border: none;
            padding: 0;
        }
        .date-picker-cell:hover .date-display-text {
            text-decoration: underline dotted;
        }

        .assigned-to-cell {
            position: relative;
            min-width: 150px;
        }

        .assigned-to-select-wrap {
            position: relative;
            display: inline-block;
            width: 100%;
        }

        .assigned-to-dropdown {
            width: 100%;
            padding: 3px 20px 3px 6px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            background: #ffffff;
            color: #111827;
            font-size: 13px;
            line-height: 1.4;
            appearance: none;
            outline: none;
        }

        .assigned-to-edit-btn {
            position: absolute;
            bottom: 3px;
            right: 4px;
            width: 16px;
            height: 16px;
            font-size: 10px;
            line-height: 1;
            padding: 0;
            border: none;
            background: transparent;
            color: #9ca3af;
            cursor: pointer;
            opacity: 0.5;
            transition: opacity 0.15s;
        }

        .assigned-to-edit-btn:hover {
            opacity: 1;
            background: transparent;
        }

        .assigned-to-manager-popup {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            box-shadow: 0 6px 18px rgba(15,23,42,0.11);
            min-width: 180px;
            overflow: hidden;
        }

        .assigned-to-manager-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 7px 11px;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            font-weight: 600;
            font-size: 11px;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }

        .assigned-to-manager-close {
            background: none;
            border: none;
            cursor: pointer;
            font-size: 12px;
            color: #9ca3af;
            padding: 1px 4px;
            border-radius: 3px;
            line-height: 1;
        }

        .assigned-to-manager-close:hover {
            background: #f1f5f9;
            color: #374151;
        }

        .assigned-to-manager-list {
            max-height: 140px;
            overflow-y: auto;
            padding: 3px 0;
        }

        .assigned-to-manager-item {
            display: flex;
            align-items: center;
            gap: 7px;
            padding: 5px 11px;
            cursor: pointer;
            font-size: 12px;
            color: #374151;
            transition: background 0.1s;
        }

        .assigned-to-manager-item:hover {
            background: #f1f5f9;
        }

        .assigned-to-manager-item input[type="radio"] {
            accent-color: #3b82f6;
            cursor: pointer;
            width: 12px;
            height: 12px;
        }

        .assigned-to-manager-actions {
            display: flex;
            gap: 6px;
            padding: 7px 11px;
            border-top: 1px solid #e2e8f0;
            background: #f8fafc;
        }

        .assigned-to-manager-add,
        .assigned-to-manager-delete {
            flex: 1;
            padding: 5px 0;
            font-size: 11px;
            font-weight: 500;
            border-radius: 5px;
            cursor: pointer;
            border: 1px solid;
            transition: all 0.15s;
        }

        .assigned-to-manager-add {
            background: #eff6ff;
            color: #2563eb;
            border-color: #bfdbfe;
        }

        .assigned-to-manager-add:hover {
            background: #dbeafe;
        }

        .assigned-to-manager-delete {
            background: #fef2f2;
            color: #dc2626;
            border-color: #fecaca;
        }

        .assigned-to-manager-delete:hover {
            background: #fee2e2;
        }

        .comment-cell {
            min-width: 220px;
            max-width: 320px;
        }

        .comment-cell-action {
            width: 100%;
            min-height: 44px;
            padding: 10px 12px;
            border: 1px solid #d1d5db;
            border-radius: 10px;
            background: #ffffff;
            color: #111827;
            text-align: left;
            cursor: pointer;
            white-space: normal;
            overflow: hidden;
            text-overflow: ellipsis;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            line-height: 1.45;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .comment-cell-action:hover {
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.12);
        }

        .comment-modal-overlay {
            position: fixed;
            z-index: 3000;
            width: 320px;
            max-width: min(320px, calc(100vw - 24px));
            background: #ffffff;
            border: 1px solid #d1d5db;
            border-radius: 14px;
            box-shadow: 0 20px 40px rgba(15, 23, 42, 0.18);
            padding: 16px;
            display: none;
        }

        .comment-modal {
            width: 100%;
            background: #ffffff;
            border-radius: 12px;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .comment-modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .comment-modal-header h3 {
            margin: 0;
            font-size: 18px;
            color: #111827;
        }

        .comment-modal-close {
            border: none;
            background: transparent;
            font-size: 20px;
            color: #6b7280;
            cursor: pointer;
        }

        .comment-modal textarea {
            width: 100%;
            min-height: 240px;
            border: 1px solid #d1d5db;
            border-radius: 12px;
            padding: 14px;
            font-size: 14px;
            line-height: 1.5;
            resize: vertical;
            box-sizing: border-box;
        }

        .comment-modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }

        .comment-modal-actions button {
            padding: 10px 16px;
            border-radius: 10px;
            border: 1px solid #d1d5db;
            cursor: pointer;
            font-weight: 600;
        }

        .comment-modal-cancel {
            background: #f8fafc;
            color: #374151;
        }

        .comment-modal-save {
            background: #667eea;
            color: #ffffff;
            border-color: #667eea;
        }

        /* Row color styles based on reply_status */
        .leads-table tr[data-status="fresh"],
        .leads-table tr[data-status="followup initiated"] {
            background-color: #ffffff;
            color: #000;
        }

        .leads-table tr[data-status="discussion in progress"] {
            background-color: #fff2cc;
            color: #000;
        }

        .leads-table tr[data-status="quotation sent"] {
            background-color: #d9ead3;
            color: #000;
        }

        .leads-table tr[data-status="deal confirmed"] {
            background-color: #16a34a;
            color: #fff;
        }

        .leads-table tr[data-status="not interested"] {
            background-color: #7f1d1d;
            color: #fff;
        }

        .leads-table tr[data-status="not available"] {
            background-color: #fecaca;
            color: #000;
        }

        .leads-table tr[data-status="duplicate entry"],
        .leads-table tr[data-status="duplicate"] {
            background-color: #e2e8f0;
            color: #000;
        }

        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            padding: 16px 20px;
            background: #f8fafc;
            border-top: 1px solid #e5e7eb;
        }

        .pagination-btn {
            padding: 6px 11px;
            border: 1px solid #d1d5db;
            background: white;
            border-radius: 6px;
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            color: #1f2937;
            transition: all 0.18s ease;
            min-width: 34px;
            text-align: center;
        }

        .pagination-btn:hover:not(:disabled) {
            background: #f3f4f6;
            border-color: #9ca3af;
        }

        .pagination-btn:disabled {
            opacity: 0.4;
            cursor: not-allowed;
        }

        .pagination-btn.active {
            background: #667eea;
            color: white;
            border-color: #667eea;
            box-shadow: 0 1px 4px rgba(102,126,234,.35);
        }

        .pagination-ellipsis {
            padding: 6px 4px;
            font-size: 13px;
            color: #9ca3af;
            user-select: none;
        }

        .pagination-info {
            font-size: 12px;
            color: #6b7280;
            padding: 0 8px;
        }

        .per-page-select {
            padding: 5px 8px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 12px;
            color: #374151;
            background: white;
            cursor: pointer;
            margin-left: 10px;
        }
        .per-page-label {
            font-size: 12px;
            color: #6b7280;
            margin-left: 6px;
        }

        @media (max-width: 640px) {
            .navbar {
                flex-direction: column;
                gap: 15px;
            }
            .navbar h1 {
                font-size: 18px;
            }
            .dashboard-header {
                flex-direction: column;
                align-items: flex-start;
            }
            .metrics-grid {
                grid-template-columns: 1fr;
            }
            .charts-wrapper {
                grid-template-columns: 1fr;
            }
            table {
                font-size: 12px;
            }
            table th, table td {
                padding: 10px 8px;
            }
            .btn-small {
                padding: 5px 8px;
                font-size: 10px;
            }
            .table-toolbar {
                flex-direction: column;
                align-items: stretch;
            }
            .search-wrapper {
                flex-direction: column;
            }
        }

        /* Sheen animation for brand title - match metric number sheen */
        .navbar-title.sheen {
            position: relative;
            display: inline-block;
            color: #ffffff;
            overflow: hidden;
            font-weight: 700;
        }
        .navbar-title.sheen::after {
            content: '';
            position: absolute;
            left: -240%;
            top: 0;
            width: 180%;
            height: 100%;
            background: linear-gradient(120deg,
                transparent 0%,
                rgba(255,255,255,1) 40%,
                rgba(255,255,255,0.98) 48%,
                rgba(255,255,255,0.85) 54%,
                transparent 100%);
            transform: skewX(-16deg);
            pointer-events: none;
            opacity: 0;
            filter: blur(1px);
            will-change: transform;
            animation: valueSheen 10s cubic-bezier(.3,.0,.2,1) infinite;
            -webkit-animation: valueSheen 10s cubic-bezier(.3,.0,.2,1) infinite;
            z-index: 1;
        }
    </style>
</head>
<body>
    <!-- Navigation Bar -->
    <div class="navbar">
        <div class="navbar-left">
            <div class="brand-row">
                <a href="https://b2bgrowthexpo.com" target="_blank" rel="noopener noreferrer" class="brand-logo-wrapper" title="B2B Growth Expo CRM">
                    <span class="brand-logo-page page-1"></span>
                    <span class="brand-logo-page page-2"></span>
                    <span class="brand-logo-page page-3"></span>
                    <span class="brand-logo-page page-4"></span>
                    <span class="brand-logo-overlay"></span>
                    <img src="Images/B2B.png" alt="B2B Growth Expo" class="brand-logo" />
                </a>
                <div class="navbar-title sheen">B2B Growth Expo CRM</div>
            </div>
            <button id="hamburgerBtn" class="hamburger" aria-label="Open menu">
                <span class="hamburger-line"></span>
                <span class="hamburger-line"></span>
                <span class="hamburger-line"></span>
                <span class="hamburger-label">B2B</span>
            </button>
        </div>
        <div class="user-info">
            <div class="navbar-clock" id="navbarClock" title="Current local time">
                ⏱️ <span id="navbarClockTime">12:00:00 PM</span>
            </div>
            <!-- Notification Bell -->
            <div class="notif-bell-wrap" id="notifBellWrap">
                <button class="notif-bell-btn" id="notifBellBtn" onclick="toggleNotifPanel(event)" title="Notifications" type="button">
                    🔔
                    <span class="notif-badge" id="notifBadge" data-count="0">0</span>
                </button>
                <div class="notif-panel" id="notifPanel">
                    <div class="notif-panel-header">
                        <span>Notifications</span>
                        <div class="notif-header-actions">
                            <button class="notif-action-btn" onclick="markAllNotificationsRead()" title="Mark all as read">Mark all read</button>
                            <button class="notif-action-btn" id="notifClearSelectedBtn" onclick="clearSelectedNotifications()" title="Remove checked notifications" disabled style="opacity:0.4">Clear selected</button>
                            <button class="notif-action-btn notif-action-danger" onclick="clearNotifications('all')" title="Remove all notifications">Clear all</button>
                        </div>
                    </div>
                    <div class="notif-list" id="notifList">
                        <div class="notif-empty">No notifications yet</div>
                    </div>
                </div>
            </div>
            <div class="user-menu-wrapper" id="userMenuWrapper">
                <button class="user-menu-btn" id="userMenuBtn" data-default-name="<?php echo htmlspecialchars($current_user); ?>" onclick="toggleUserMenu(event)" type="button">
                    <?php echo buildNavbarAvatarHtml($nav_photo, 'navbar-user-av'); ?>
                    <span id="navbarUserNameText"><?php echo htmlspecialchars($nav_display_name); ?></span>
                </button>
                <div class="user-menu-dropdown" id="userMenuDropdown">
                    <div class="user-menu-header">
                        <span class="user-menu-avatar" id="dropdownUserAvatar"><?php echo buildNavbarAvatarHtml($nav_photo, 'navbar-user-av'); ?></span>
                        <div>
                            <div class="user-menu-name" id="dropdownUserName"><?php echo htmlspecialchars($nav_display_name); ?></div>
                            <div class="user-menu-email"><?php echo htmlspecialchars($_SESSION['email'] ?? ''); ?></div>
                        </div>
                    </div>
                    <div class="user-menu-divider"></div>
                    <button class="user-menu-item" type="button" onclick="openUserProfile()">
                        <span class="user-menu-icon">👤</span> User Profile
                    </button>
                    <button class="user-menu-item" type="button" onclick="openAccountSettings()">
                        <span class="user-menu-icon">⚙️</span> Account Settings
                    </button>
                    <div class="theme-hover-group">
                        <button class="user-menu-item user-menu-item--has-sub" type="button" tabindex="-1">
                            <span class="user-menu-icon">🎨</span> Themes
                            <span class="user-menu-chevron" id="themePanelChevron">›</span>
                        </button>
                        <div class="user-menu-theme-panel" id="userMenuThemePanel">
                            <button type="button" class="theme-dot-btn" data-theme="light" data-label="Light Mode" title="Light"><div class="theme-dot theme-dot--light"></div></button>
                            <button type="button" class="theme-dot-btn" data-theme="warm"  data-label="Warm Mode"  title="Warm" ><div class="theme-dot theme-dot--warm" ></div></button>
                            <button type="button" class="theme-dot-btn" data-theme="dark"  data-label="Dark Mode"  title="Dark" ><div class="theme-dot theme-dot--dark" ></div></button>
                        </div>
                    </div>
                    <div class="user-menu-divider"></div>
                    <a class="user-menu-item" href="mailto:support@b2bgrowthhub.com?subject=CRM%20Support%20Request">
                        <span class="user-menu-icon">🎧</span> Support
                    </a>
                    <button class="user-menu-item user-menu-item--danger" type="button" onclick="logout()">
                        <span class="user-menu-icon">⏻</span> Logout
                    </button>
                </div>
            </div>
            <!-- Legacy theme picker kept hidden so existing JS still works -->
            <div id="themePickerButton" style="display:none"></div>
            <div id="themeDropdown" class="theme-dropdown" style="display:none !important"></div>
        </div>
    </div>

    <!-- Sidebar Navigation -->
    <div id="sidebarOverlay" class="sidebar-overlay"></div>
    <aside id="sidebar" class="sidebar" aria-hidden="true">
        <div class="sidebar-header">
            <a href="https://b2bgrowthexpo.com" target="_blank" rel="noopener noreferrer" class="sidebar-brand-link">
                <img src="Images/B2B.png" alt="B2B Growth Expo" class="sidebar-brand-image" />
            </a>
        </div>
        <div class="sidebar-list" id="sidebarList">
            <div class="sidebar-item active" onclick="showHomeView()"><span class="sidebar-category-icon">🏠</span>Dashboard</div>
            <div class="sidebar-category" id="salesManagementCategory">
                <div class="sidebar-category-header" onclick="toggleSidebarCategory(this)">
                    <span class="sidebar-category-icon">💼</span>
                    <span class="sidebar-category-label">Sales Management</span>
                    <span class="sidebar-category-arrow">›</span>
                </div>
                <div class="sidebar-submenu" id="salesSubmenu"></div>
            </div>
            <div class="sidebar-category">
                <div class="sidebar-category-header" onclick="toggleSidebarCategory(this)">
                    <span class="sidebar-category-icon">🏢</span>
                    <span class="sidebar-category-label">Exhibitor Management</span>
                    <span class="sidebar-category-arrow">›</span>
                </div>
                <div class="sidebar-submenu">
                    <div class="sidebar-item" data-tab="exhibitors" onclick="showSheetTab('exhibitors')">🏢 Onboarded Exhibitors</div>
                </div>
            </div>
            <div class="sidebar-category">
                <div class="sidebar-category-header" onclick="toggleSidebarCategory(this)">
                    <span class="sidebar-category-icon">🎤</span>
                    <span class="sidebar-category-label">Speakers Management</span>
                    <span class="sidebar-category-arrow">›</span>
                </div>
                <div class="sidebar-submenu">
                    <div class="sidebar-item" data-tab="speakers" onclick="showSheetTab('speakers')">🎤 Onboarded Speakers</div>
                    <div class="sidebar-item" data-tab="speaker_execution" onclick="showSheetTab('speaker_execution')">🎬 Speaker Execution</div>
                </div>
            </div>
            <div class="sidebar-category">
                <div class="sidebar-category-header" onclick="toggleSidebarCategory(this)">
                    <span class="sidebar-category-icon">📣</span>
                    <span class="sidebar-category-label">Marketing Management</span>
                    <span class="sidebar-category-arrow">›</span>
                </div>
                <div class="sidebar-submenu">
                    <div class="sidebar-item" data-tab="email_campaigns" onclick="showSheetTab('email_campaigns')">✉️ Email Campaigns</div>
                    <div class="sidebar-item" data-tab="sms_campaigns" onclick="showSheetTab('sms_campaigns')">📱 SMS Campaigns</div>
                </div>
            </div>
        </div>

        <!-- Google Account Sync Section -->
        <div class="sidebar-auth-section">
            <button class="sidebar-auth-button" onclick="openGoogleAuthWindow()" title="Sign into Google to enable editing">
                🔑 Sync Google Account
            </button>
            <button class="sidebar-refresh-link" onclick="refreshSheetView()" title="Refresh to apply new authentication">
                🔄 Refresh Sheet View
            </button>
        </div>
    </aside>

    <div id="uiNotification" class="ui-notification"></div>

    <!-- Main Container -->
    <div class="container">
        <!-- New Complete Dashboard Interface -->
        <div id="dashboardView" style="display: block;">
            <!-- Dashboard Header -->
            <div class="dashboard-header">
            <div class="dashboard-title">
                <h2>🖥️ Welcome, <?php echo $first_name; ?>!</h2>
            </div>
            <div class="dashboard-ai-search">
                <div class="ai-search-input-wrapper">
                    <textarea id="aiSearchInput" class="dashboard-ai-search-input" rows="2" placeholder="Ask Anything..." aria-label="AI chat input"></textarea>
                    <button id="aiVoiceSearchButton" type="button" class="ai-search-action ai-search-action-voice" title="Start voice input">🎤︎︎</button>
                </div>
                <div id="aiSearchResponse" class="ai-search-response hidden" role="status" aria-live="polite"></div>
            </div>
            <div class="dashboard-filters">
                    <div class="role-dropdown-wrapper">
                        <label for="dashboardRoleFilter">Filter by Role:</label>
                        <select id="dashboardRoleFilter" class="role-dropdown" onchange="updateDashboardByRole()">
                            <option value="all">All Leads</option>
                            <option value="exhibitors">Exhibitors</option>
                            <option value="speakers">Speakers</option>
                            <option value="investors">Pitch Investors</option>
                            <option value="sponsors">Sponsors</option>
                            <option value="partners">Partners</option>
                            <option value="members">Members</option>
                        </select>
                    </div>
                    <div class="role-dropdown-wrapper">
                        <label for="dashboardShowFilter">Filter by Show:</label>
                        <select id="dashboardShowFilter" class="role-dropdown" onchange="updateDashboardByRole()">
                            <option value="">All Shows</option>
                            <?php 
                            foreach (getOrderedShowList() as $show): 
                                $showValue = $show['name'];
                            ?>
                                <option value="<?php echo htmlspecialchars($showValue); ?>">
                                    <?php echo htmlspecialchars($showValue); ?>
                                </option>
                            <?php 
                            endforeach; 
                            ?>
                        </select>
                    </div>
                </div>
            </div>
            <!-- ZONE 1: High-Level Control Card Panel -->
            <div class="metrics-grid" id="metricsGrid">
                <div class="metric-card">
                    <span class="metric-wave" aria-hidden="true"></span>
                    <div class="metric-label">📥 Total Incoming</div>
                    <p class="metric-value" id="metric-total-incoming"><?php echo $dashboardMetrics['total_incoming']; ?></p>
                    <div class="metric-description">All leads</div>
                </div>
                <?php if ($canSeeRevenue): ?>
                <div class="metric-card action-required" style="position:relative;">
                    <span class="metric-wave" aria-hidden="true"></span>
                    <?php if (($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com'): ?>
                    <button id="revenueAccessBtn" type="button" title="Manage revenue access" onclick="toggleRevenueDropdown(event)"
                        style="position:absolute;top:8px;right:8px;width:22px;height:22px;border-radius:50%;background:transparent;border:1px solid rgba(146,64,14,.3);cursor:pointer;font-size:12px;color:#92400e;display:flex;align-items:center;justify-content:center;line-height:1;padding:0;">⌄</button>
                    <div id="revenueAccessDropdown" style="display:none;position:absolute;top:28px;right:6px;background:#fff;border:1px solid #e5e7eb;border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.15);z-index:999;min-width:210px;padding:8px 0;">
                        <div style="padding:6px 12px 4px;font-size:11px;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:.05em;">Revenue Access</div>
                        <?php foreach ($revenueStaffList as $su): ?>
                        <div style="display:flex;align-items:center;justify-content:space-between;padding:5px 12px;gap:8px;">
                            <span style="font-size:12px;color:#374151;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:130px;" title="<?= htmlspecialchars($su['email']) ?>">
                                <?= htmlspecialchars(explode('@', $su['email'])[0]) ?>
                            </span>
                            <button type="button"
                                class="rev-staff-toggle"
                                data-uid="<?= $su['id'] ?>"
                                data-state="<?= $su['can_see_revenue'] ? '1' : '0' ?>"
                                style="flex-shrink:0;border:none;cursor:pointer;border-radius:999px;width:36px;height:20px;position:relative;background:<?= $su['can_see_revenue'] ? '#15803d' : '#d1d5db' ?>;transition:background .2s;">
                                <span style="position:absolute;top:2px;width:16px;height:16px;border-radius:50%;background:#fff;transition:left .2s;left:<?= $su['can_see_revenue'] ? '18px' : '2px' ?>;"></span>
                            </button>
                        </div>
                        <?php endforeach; ?>
                        <?php if (empty($revenueStaffList)): ?>
                        <div style="padding:8px 12px;font-size:12px;color:#9ca3af;">No staff users found.</div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <div class="metric-label">💰 Total Revenue</div>
                    <p class="metric-value" id="metric-total-revenue">£<?php echo number_format($dashboardMetrics['total_revenue'], 0); ?></p>
                    <div class="metric-description">From confirmed bookings</div>
                </div>
                <?php endif; ?>
                <div class="metric-card nurturing">
                    <span class="metric-wave" aria-hidden="true"></span>
                    <div class="metric-label">📊 Conversion Rate</div>
                    <p class="metric-value" id="metric-conversion-rate"><?php echo $dashboardMetrics['conversion_rate']; ?>%</p>
                    <div class="metric-description">Incoming to confirmed</div>
                </div>
                <div class="metric-card confirmed">
                    <span class="metric-wave" aria-hidden="true"></span>
                    <div class="metric-label">✅ Deals Confirmed</div>
                    <p class="metric-value" id="metric-confirmed"><?php echo $dashboardMetrics['confirmed_bookings']; ?></p>
                    <div class="metric-description">Deal confirmed</div>
                </div>
            </div>

            <div class="show-carousel-wrapper">
                <div class="show-carousel" id="showCarousel" aria-label="Show metrics carousel">
                    <?php
                    $showMetricsByRole = getShowMetricsForRole($selectedRole);
                    $orderedShows = getOrderedShowList();
                    // Find the next upcoming show (closest future date)
                    $todayTs = strtotime(date('Y-m-d'));
                    $upcomingShowKey = '';
                    $minDiff = PHP_INT_MAX;
                    foreach ($orderedShows as $s) {
                        $sDate = $s['start_date'] ?? null;
                        if ($sDate) {
                            $diff = strtotime($sDate) - $todayTs;
                            if ($diff >= 0 && $diff < $minDiff) {
                                $minDiff = $diff;
                                $upcomingShowKey = $s['id'];
                            }
                        }
                    }
                    foreach ($orderedShows as $index => $show):
                        $showName = trim($show['name']);
                        if ($showName === '') continue;
                        $meta = findShowMetadata($showName);
                        $metrics = $showMetricsByRole[$showName] ?? ['contact_initiated' => 0, 'happy_to_proceed' => 0, 'confirmed' => 0];
                        $extraClass = ($meta['id'] ?? '') === $upcomingShowKey ? ' upcoming' : '';
                    ?>
                            <button type="button" class="show-card<?php echo $extraClass; ?>" style="--show-title-color: <?php echo htmlspecialchars(getShowTitleColor($showName), ENT_QUOTES); ?>;" onclick="selectShowFilter(<?php echo json_encode($showName, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>)" data-show-name="<?php echo htmlspecialchars($showName, ENT_QUOTES); ?>" data-show-key="<?php echo htmlspecialchars($meta['id'] ?? strtolower($showName), ENT_QUOTES); ?>">
                                <span class="show-wave" aria-hidden="true"></span>
                            <div class="show-card-header">
                                <a href="<?php echo htmlspecialchars($meta['link']); ?>" class="show-card-title-link" target="_blank" rel="noopener noreferrer" onclick="event.stopPropagation();"><?php echo strtoupper(htmlspecialchars($meta['name'])); ?></a>
                                <div class="show-card-date-row">
                                    <span class="show-card-date"><?php echo htmlspecialchars($meta['date']); ?></span>
                                    <span class="show-card-countdown" data-show-key="<?php echo htmlspecialchars($meta['id'] ?? strtolower($showName), ENT_QUOTES); ?>">
                                        <span class="show-card-countdown-label"></span>
                                    </span>
                                </div>
                            </div>
                            <div class="show-metrics">
                                <div class="show-metric show-metric-confirmed"><span class="show-metric-value"><?php echo $metrics['confirmed']; ?></span></div>
                                <div class="show-metric show-metric-happy"><span class="show-metric-value"><?php echo $metrics['happy_to_proceed']; ?></span></div>
                                <div class="show-metric show-metric-contact"><span class="show-metric-value"><?php echo $metrics['contact_initiated']; ?></span></div>
                            </div>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>


            <!-- ZONE 3: Dashboard Tabbed Charts -->
            <section class="dashboard-tab-section">
                <div class="dashboard-tabs" role="tablist" aria-label="Dashboard views">
                    <button type="button" class="dashboard-tab active" data-tab="performance" role="tab" aria-selected="true">PERFORMANCE</button>
                    <button type="button" class="dashboard-tab" data-tab="activity" role="tab" aria-selected="false">ACTIVITY</button>
                    <button type="button" class="dashboard-tab" data-tab="sources" role="tab" aria-selected="false">SOURCES</button>
                </div>

                <section class="dashboard-filter-section" aria-label="Dashboard filters">
                    <div class="dashboard-filter-bar" role="toolbar" aria-label="Filter categories">
                        <button type="button" class="filter-category-pill active" data-category="assignedTo">Assigned To</button>
                        <button type="button" class="filter-category-pill" data-category="leadSource">Lead Source</button>
                        <button type="button" class="filter-category-pill" data-category="status">Status</button>
                        <button type="button" class="filter-category-pill" data-category="paymentMethod">Payment Method</button>
                    </div>
                    <div class="filter-dropdown-wrapper">
                        <div class="filter-dropdown-panel" id="filterDropdownPanel">
                            <div class="filter-dropdown-panel-header">
                                <span id="filterDropdownHeader">Assigned To</span>
                                <button type="button" class="filter-clear-btn" data-clear="assignedTo">Clear</button>
                            </div>
                            <div class="filter-dropdown-list" id="filterDropdownOptions"></div>
                        </div>
                    </div>
                </section>

                <div class="dashboard-tab-panels">
                    <div class="dashboard-tab-panel active" id="tab-performance" role="tabpanel">
                        <div class="charts-wrapper">
                            <div class="chart-container">
                                <h3>💰 Revenue by Payment Method</h3>
                                <div class="chart-canvas-wrapper">
                                    <canvas id="revenueSourcesChart"></canvas>
                                </div>
                            </div>
                            <div class="chart-container">
                                <h3>📊 Status Distribution</h3>
                                <div class="chart-canvas-wrapper">
                                    <canvas id="statusDonutChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="dashboard-tab-panel" id="tab-activity" role="tabpanel" aria-hidden="true">
                        <div class="charts-wrapper">
                            <div class="chart-container">
                                <h3>🚦 Bottleneck by Rep</h3>
                                <div class="chart-canvas-wrapper">
                                    <canvas id="bottleneckChart"></canvas>
                                </div>
                            </div>
                            <div class="chart-container">
                                <h3>📊 Activity vs Outcome</h3>
                                <div class="chart-canvas-wrapper">
                                    <canvas id="activityOutcomeChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="dashboard-tab-panel" id="tab-sources" role="tabpanel" aria-hidden="true">
                        <div class="charts-wrapper">
                            <div class="chart-container">
                                <h3>📈 Lead Funnel</h3>
                                <div class="chart-canvas-wrapper">
                                    <canvas id="funnelChart"></canvas>
                                </div>
                            </div>
                            <div class="chart-container">
                                <h3>📊 Lead Sources Breakdown</h3>
                                <div class="chart-canvas-wrapper">
                                    <canvas id="sourcesChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ZONE 2: Compact Action Registry -->
            <div class="table-container">
                <div class="table-toolbar">
                    <div class="search-wrapper">
                        <input type="text" id="searchInput" class="search-input" placeholder="🔍 Search any column..." onkeyup="filterTableData()">
                        <?php if (($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com'): ?>
                        <button type="button" class="followup-emoji-btn undo-action-btn" id="undoActionBtn" onclick="undoLastAction()" title="Nothing to undo" disabled>↩</button>
                        <button type="button" class="followup-emoji-btn" id="deleteModeBtn" onclick="toggleDeleteMode()" title="Select records to delete">🗑️</button>
                        <button type="button" class="followup-emoji-btn" onclick="document.getElementById('csvImportModal').style.display='flex'" title="Import CSV leads">📥</button>
                        <?php endif; ?>
                        <div class="followup-range-picker">
                            <button type="button" id="followupDatePickerButton" class="followup-emoji-btn" onclick="openFollowupRangePicker()" aria-label="Open follow-up date range picker">📅</button>
                            <div id="followupCalendarOverlay" class="followup-calendar-overlay" hidden>
                                <div class="calendar-header">
                                    <button type="button" class="calendar-nav" onclick="prevFollowupMonth()" aria-label="Previous month">‹</button>
                                    <span id="calendarMonthYear" class="calendar-month-year"></span>
                                    <button type="button" class="calendar-nav" onclick="nextFollowupMonth()" aria-label="Next month">›</button>
                                </div>
                                <div class="calendar-weekdays">
                                    <div>Sun</div><div>Mon</div><div>Tue</div><div>Wed</div><div>Thu</div><div>Fri</div><div>Sat</div>
                                </div>
                                <div id="calendarDays" class="calendar-days"></div>
                                <div class="calendar-footer">
                                    <span id="selectedDateRange" class="selected-range"></span>
                                    <button type="button" class="calendar-clear-btn" onclick="clearFollowupRange()">Clear</button>
                                </div>
                            </div>
                            <input type="hidden" id="followupStartDate" name="followup_start" value="">
                            <input type="hidden" id="followupEndDate" name="followup_end" value="">
                        </div>
                        <select id="statusFilter" class="status-filter" onchange="filterTableData()">
                            <option value="">All Statuses</option>
                            <?php 
                            $seenStatuses = [];
                            foreach ($replyStatuses as $status): 
                                $statusValue = $status['reply_status'];
                                if (!in_array($statusValue, $seenStatuses, true)):
                                    $seenStatuses[] = $statusValue;
                            ?>
                                <option value="<?php echo htmlspecialchars($statusValue); ?>">
                                    <?php echo htmlspecialchars($statusValue); ?>
                                </option>
                            <?php 
                                endif;
                            endforeach; 
                            ?>
                        </select>
                    </div>
                    <button class="add-lead-btn" onclick="addNewLeadRow()">➕ Add New Lead</button>
                </div>

                <div class="table-scroll-wrap" id="tableScrollWrap">
                    <table class="leads-table" id="leadsTable">
                        <thead>
                            <tr>
                                <?php if (($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com'): ?>
                                <th id="selectAllTh" class="select-col" style="display:none;width:36px;text-align:center;padding:4px;">
                                    <input type="checkbox" id="selectAllCheckbox" title="Select all" style="cursor:pointer;width:15px;height:15px;" onchange="toggleSelectAll(this.checked)">
                                </th>
                                <?php endif; ?>
                                <th>Assigned To</th>
                                <th>Lead Date</th>
                                <th>Lead Source</th>
                                <th>Name</th>
                                <th>Company name</th>
                                <th>Mobile</th>
                                <th>Designation</th>
                                <th>Email</th>
                                <th>Interested In</th>
                                <th>Show</th>
                                <th>Next Followup</th>
                                <th>Status</th>
                                <th>Comments</th>
                                <th>Email-count</th>
                                <th>Call-count</th>
                                <th>WhatsApp-count</th>
                                <th>Company website</th>
                                <th>LinkedIn</th>
                                <th>Stand Size</th>
                                <th>Payment Method</th>
                                <th>Amount £(Incl VAT)</th>
                                <th>Payment Status</th>
                                <th>SumUp link</th>
                            </tr>
                        </thead>
                        <tbody id="leadsTableBody">
                            <!-- Populated by JavaScript -->
                        </tbody>
                    </table>
                </div>

                <div class="pagination" id="paginationContainer">
                    <!-- Populated by JavaScript -->
                </div>
            </div>
        </div>

        <div id="emailCampaignsView" class="campaign-dashboard-view" style="display:none;">
            <?php
            $orderedShows = getOrderedShowList();
            $campaignShowData = [];
            foreach ($orderedShows as $index => $show) {
                $showName = trim($show['name'] ?? '');
                if ($showName === '') {
                    continue;
                }
                $meta = findShowMetadata($showName);
                $baseSent = 1200 + ($index * 180);
                $campaignShowData[] = [
                    'name' => $showName,
                    'key' => $meta['id'] ?? strtolower($showName),
                    'sent' => $baseSent,
                    'sent_today' => 65 + ($index * 12),
                    'conversion_rate' => round(4.8 + ($index * 0.6), 1),
                    'bounce_rate' => round(1.2 + ($index * 0.2), 1),
                    'clicks' => 95 + ($index * 18),
                    'leads' => [
                        ['name' => 'Alicia James', 'company' => 'Vertex Labs', 'status' => 'Warm'],
                        ['name' => 'Mohammed Ali', 'company' => 'Northstar Ltd', 'status' => 'Interested'],
                        ['name' => 'Sophie Chen', 'company' => 'Bluepeak Group', 'status' => 'Follow-up']
                    ]
                ];
            }
            ?>
            <div class="campaign-dashboard-header">
                <div>
                    <h2>📧 Email Campaigns</h2>
                    <p>Track campaign performance, clicks, and replies by show.</p>
                </div>
                <button type="button" class="campaign-back-btn" onclick="showHomeView()">← Back to Dashboard</button>
            </div>

            <div class="campaign-metrics-grid">
                <div class="metric-card action-required">
                    <div class="metric-label">📬 Total Emails Sent</div>
                    <p class="metric-value" id="campaignMetricSent"><?php echo array_sum(array_column($campaignShowData, 'sent')); ?></p>
                    <div class="metric-description">Across all shows</div>
                </div>
                <div class="metric-card nurturing">
                    <div class="metric-label">📅 Sent Today</div>
                    <p class="metric-value" id="campaignMetricToday"><?php echo array_sum(array_column($campaignShowData, 'sent_today')); ?></p>
                    <div class="metric-description">Latest batch</div>
                </div>
                <div class="metric-card confirmed">
                    <div class="metric-label">📈 Overall Conversion Rate</div>
                    <p class="metric-value" id="campaignMetricConversion"><?php echo round(array_sum(array_column($campaignShowData, 'conversion_rate')) / max(1, count($campaignShowData)), 1); ?>%</p>
                    <div class="metric-description">Average response rate</div>
                </div>
                <div class="metric-card">
                    <div class="metric-label">📉 Overall Bounce Rate</div>
                    <p class="metric-value" id="campaignMetricBounce"><?php echo round(array_sum(array_column($campaignShowData, 'bounce_rate')) / max(1, count($campaignShowData)), 1); ?>%</p>
                    <div class="metric-description">Undelivered contacts</div>
                </div>
            </div>

            <div class="show-carousel-wrapper campaign-carousel-wrapper">
                <button type="button" class="carousel-control carousel-control-left" aria-label="Scroll campaign carousel left">
                    <span class="carousel-control-icon">⟨</span>
                </button>
                <div class="show-carousel campaign-show-carousel" id="emailCampaignShowCarousel">
                    <?php foreach ($campaignShowData as $index => $show): ?>
                        <button type="button" class="show-card campaign-show-card<?php echo $index === 0 ? ' selected' : ''; ?>" data-show-name="<?php echo htmlspecialchars($show['name'], ENT_QUOTES); ?>" data-show-key="<?php echo htmlspecialchars($show['key'], ENT_QUOTES); ?>">
                            <div class="show-card-header">
                                <span class="show-card-title-link"><?php echo strtoupper(htmlspecialchars($show['name'])); ?></span>
                                <div class="show-card-date-row">
                                    <span class="show-card-date">Campaign performance</span>
                                </div>
                            </div>
                            <div class="campaign-show-metrics">
                                <div class="campaign-stat-pill"><span>Sent</span><strong><?php echo number_format($show['sent']); ?></strong></div>
                                <div class="campaign-stat-pill"><span>Today</span><strong><?php echo $show['sent_today']; ?></strong></div>
                                <div class="campaign-stat-pill"><span>Conv.</span><strong><?php echo $show['conversion_rate']; ?>%</strong></div>
                            </div>
                            <div class="campaign-card-footer">
                                <span>↗ View leads</span>
                            </div>
                        </button>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="carousel-control carousel-control-right" aria-label="Scroll campaign carousel right">
                    <span class="carousel-control-icon">⟩</span>
                </button>
            </div>

            <div class="campaign-grid-two">
                <div class="campaign-panel">
                    <div class="campaign-panel-header">📊 Emails sent vs conversion by show</div>
                    <div class="campaign-chart-wrap">
                        <canvas id="emailCampaignPerformanceChart"></canvas>
                    </div>
                </div>
                <div class="campaign-panel">
                    <div class="campaign-panel-header">🔗 Link clicks by show</div>
                    <div class="campaign-chart-wrap">
                        <canvas id="emailCampaignClicksChart"></canvas>
                    </div>
                </div>
            </div>

            <div class="campaign-grid-two campaign-composer-grid">
                <div class="campaign-panel">
                    <div class="campaign-panel-header">✉️ Compose & schedule campaign</div>
                    <form class="campaign-compose-form" method="post" enctype="multipart/form-data">
                        <label>
                            Subject
                            <input type="text" value="Expo follow-up invitation" />
                        </label>
                        <label>
                            Message
                            <textarea rows="4">Hello team, we are sharing the latest expo updates and invite you to book your place.</textarea>
                        </label>
                        <div class="campaign-form-row">
                            <label>
                                Schedule time
                                <input type="datetime-local" value="2026-06-26T16:00" />
                            </label>
                            <label>
                                Duration
                                <input type="text" value="2 hours" />
                            </label>
                        </div>
                        <div class="campaign-form-row">
                            <label>
                                Emails per batch
                                <input type="number" value="150" />
                            </label>
                            <label>
                                Ticket link
                                <input type="url" value="https://b2bgrowthexpo.com/ticket" />
                            </label>
                        </div>
                        <label>
                            Recipient database upload
                            <input type="file" name="campaign_recipient_file" accept=".csv,.xlsx,.xls" />
                        </label>
                        <div class="campaign-upload-hint">Expected format: a CSV/XLSX file with a header row and an email column such as email, name, company. The uploaded list will be used as the source for recipients.</div>
                        <?php if (!empty($campaignRecipientUploadMessage)): ?>
                            <div class="campaign-upload-status<?php echo $campaignRecipientCount > 0 ? '' : ' error'; ?>">
                                <?php echo htmlspecialchars($campaignRecipientUploadMessage); ?>
                            </div>
                        <?php endif; ?>
                        <label>
                            Media pack
                            <input type="text" value="Expo media pack v3.pdf" />
                        </label>
                        <button type="submit" class="campaign-action-btn">Schedule campaign</button>
                    </form>
                </div>
                <div class="campaign-panel">
                    <div class="campaign-panel-header">� Campaign leads</div>
                    <div class="campaign-leads-toolbar">
                        <input type="text" id="campaignLeadsSearch" class="campaign-leads-search" placeholder="Search by name, company, email, status..." oninput="filterCampaignLeadsTable()" />
                        <div class="campaign-leads-hint">Use commas to filter multiple terms, such as fresh, sales</div>
                    </div>
                    <div class="campaign-leads-table-wrap">
                        <table class="campaign-leads-table">
                            <thead>
                                <tr>
                                    <th>Email Count</th>
                                    <th>Full Name</th>
                                    <th>Company</th>
                                    <th>Designation</th>
                                    <th>Email</th>
                                    <th>Phone</th>
                                    <th>Campaign</th>
                                    <th>Status</th>
                                    <th>Last Interaction Date</th>
                                </tr>
                            </thead>
                            <tbody id="campaignLeadsTableBody">
                                <?php if (empty($campaignLeads)): ?>
                                    <tr>
                                        <td colspan="9" class="campaign-empty-state">Upload a recipient database to populate this table.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($campaignLeads as $lead): ?>
                                        <tr data-campaign-lead-row>
                                            <td><?php echo htmlspecialchars((string)($lead['email_count'] ?? 1)); ?></td>
                                            <td><?php echo htmlspecialchars($lead['full_name'] ?? ''); ?></td>
                                            <td><?php echo htmlspecialchars($lead['company'] ?? ''); ?></td>
                                            <td><?php echo htmlspecialchars($lead['designation'] ?? ''); ?></td>
                                            <td><?php echo htmlspecialchars($lead['email'] ?? ''); ?></td>
                                            <td><?php echo htmlspecialchars($lead['phone'] ?? ''); ?></td>
                                            <td><?php echo htmlspecialchars($lead['campaign'] ?? ''); ?></td>
                                            <td><?php echo htmlspecialchars($lead['status'] ?? 'fresh'); ?></td>
                                            <td><?php echo htmlspecialchars($lead['last_interaction_date'] ?? ''); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="campaign-grid-two campaign-bottom-grid">
                <div class="campaign-panel campaign-replies-panel">
                    <div class="campaign-panel-header">🗓️ Upcoming replies</div>
                    <div id="campaignRepliesList" class="campaign-replies-list"></div>
                </div>
                <div class="campaign-panel campaign-thread-panel">
                    <div class="campaign-panel-header">💬 Reply window</div>
                    <div class="campaign-thread">
                        <div class="campaign-thread-header">
                            <strong>Alex Morgan</strong>
                            <span>Replying to expo invitation</span>
                        </div>
                        <div class="campaign-thread-body">
                            <p>Hi team, I’m interested in the next available slot and would like the brochure.</p>
                        </div>
                        <textarea rows="5" placeholder="Write your reply..."></textarea>
                        <div class="campaign-thread-actions">
                            <button type="button" class="campaign-action-btn">Send reply</button>
                            <button type="button" class="campaign-secondary-btn">Save draft</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Header -->
        <div class="header" id="mainHeader">
            <h2>Dashboard</h2>
            <p>Manage and track all leads in one place</p>
        </div>

        <!-- Statistics Cards -->
        <div id="dashboardStats" class="stats-grid">
            <div class="stat-card">
                <div class="stat-card-label">📈 Total Leads</div>
                <div class="stat-card-value"><?php echo $total_stats['total'] ?? 0; ?></div>
                <div class="stat-card-change">Active in CRM</div>
            </div>

            <div class="stat-card">
                <div class="stat-card-label">📅 Meeting Booked</div>
                <div class="stat-card-value"><?php echo $total_stats['meeting_booked'] ?? 0; ?></div>
                <div class="stat-card-change">Requires follow-up</div>
            </div>

            <div class="stat-card">
                <div class="stat-card-label">✅ Quotation Sent</div>
                <div class="stat-card-value"><?php echo $total_stats['happy_to_proceed'] ?? 0; ?></div>
                <div class="stat-card-change">Quotation issued</div>
            </div>

            <div class="stat-card">
                <div class="stat-card-label">🎉 Deal Confirmed</div>
                <div class="stat-card-value"><?php echo $total_stats['confirmed'] ?? 0; ?></div>
                <div class="stat-card-change">Closed deals</div>
            </div>
        </div>

        <!-- Google Sheets Iframe Containers -->
        <div id="sheetsContainer">
            <!-- Sheet containers will be dynamically generated here -->
        </div>

        <!-- Leads Table -->
        <div id="listView" class="table-wrapper">
            <div class="table-header">
                <h3>All Leads</h3>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                                        <tr>
                                <th>Assigned To</th>
                                <th>Lead Date</th>
                                <th>Lead Source</th>
                                <th>Name</th>
                                <th>Company name</th>
                                <th>Mobile</th>
                                <th>Designation</th>
                                <th>Email</th>
                                <th>Interested In</th>
                                <th>Show</th>
                                <th>Next Followup</th>
                                <th>Status</th>
                                <th>Comments</th>
                                <th>Email-count</th>
                                <th>Call-count</th>
                                <th>WhatsApp-count</th>
                                <th>Company website</th>
                                <th>LinkedIn</th>
                                <th>Stand Size</th>
                                <th>Payment Method</th>
                                <th>Amount £(Incl VAT)</th>
                                <th>Payment Status</th>
                                <th>SumUp link</th>
                            </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($leads)): ?>
                            <tr>
                                <td colspan="24" style="text-align: center; padding: 30px; color: #999;">
                                    No leads found. Start by adding new leads through the webhook.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($leads as $lead): ?>
                                <?php 
                                $color_info = getRowColor($lead);
                                ?>
                                <tr data-color="<?php echo $color_info['color_class']; ?>" 
                                    data-status="<?php echo htmlspecialchars(strtolower(trim($lead['reply_status'] ?? 'fresh'))); ?>"
                                    data-email="<?php echo htmlspecialchars($lead['email']); ?>"
                                    style="background-color: <?php echo $color_info['bg']; ?>; color: <?php echo $color_info['text']; ?>;">
                                    <td><?php echo htmlspecialchars($lead['assigned_to'] ?? 'Unassigned'); ?></td>
                                    <?php
                                        $ldISO = $lead['lead_date'] ? date('Y-m-d', strtotime($lead['lead_date'])) : '';
                                        $ldDisplay = $ldISO ? date('d F Y', strtotime($ldISO)) : '-';
                                    ?>
                                    <td class="date-picker-cell">
                                        <span class="date-display-text"><?php echo htmlspecialchars($ldDisplay); ?></span>
                                        <input type="date" data-field="lead_date" value="<?php echo htmlspecialchars($ldISO); ?>">
                                    </td>
                                    <td><?php echo htmlspecialchars($lead['lead_source'] ?? '-'); ?></td>
                                    <td class="lead-name-cell">
                                        <?php echo htmlspecialchars($lead['first_name'] . ' ' . $lead['last_name']); ?>
                                        <button type="button" class="lead-profile-button" data-email="<?php echo htmlspecialchars($lead['email'], ENT_QUOTES); ?>" title="Open registration details">ⓘ</button>
                                        <button type="button" class="lead-msg-button" title="Open in Messenger"
                                            data-email="<?php echo htmlspecialchars($lead['email'], ENT_QUOTES); ?>"
                                            data-name="<?php echo htmlspecialchars(trim($lead['first_name'].' '.$lead['last_name']), ENT_QUOTES); ?>"
                                            data-company="<?php echo htmlspecialchars($lead['company_name']??'', ENT_QUOTES); ?>"
                                            data-mobile="<?php echo htmlspecialchars($lead['mobile']??'', ENT_QUOTES); ?>">💬</button>
                                    </td>
                                    <td><?php echo htmlspecialchars($lead['company_name'] ?? '-'); ?></td>
                                    <td><?php echo formatPhoneDisplay($lead['mobile']); ?></td>
                                    <td><?php echo htmlspecialchars($lead['designation'] ?? '-'); ?></td>
                                    <td>
                                        <a href="mailto:<?php echo htmlspecialchars($lead['email']); ?>" 
                                           style="color: inherit; text-decoration: none;">
                                            <?php echo htmlspecialchars($lead['email']); ?>
                                        </a>
                                    </td>
                                    <td><?php echo htmlspecialchars($lead['interested_in'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($lead['show_name'] ?? '-'); ?></td>
                                    <?php
                                        $nfISO = $lead['next_followup'] ? date('Y-m-d', strtotime($lead['next_followup'])) : '';
                                        $nfDisplay = $nfISO ? date('d F Y', strtotime($nfISO)) : '-';
                                    ?>
                                    <td class="date-picker-cell">
                                        <span class="date-display-text"><?php echo htmlspecialchars($nfDisplay); ?></span>
                                        <input type="date" data-field="next_followup" value="<?php echo htmlspecialchars($nfISO); ?>">
                                    </td>
                                    <td>
                                        <span class="status-badge"><?php echo $color_info['status']; ?></span>
                                    </td>
                                    <td class="comment-cell">
                                        <button type="button"
                                                class="comment-cell-action"
                                                data-email="<?php echo htmlspecialchars($lead['email'], ENT_QUOTES); ?>"
                                                data-comment="<?php echo htmlspecialchars($lead['comments'] ?? '', ENT_QUOTES); ?>"
                                                title="<?php echo htmlspecialchars($lead['comments'] ?? ''); ?>">
                                            <?php echo htmlspecialchars(!empty($lead['comments']) ? truncateComment($lead['comments'], 40) : 'No comments'); ?>
                                        </button>
                                    </td>
                                    <td contenteditable="true" data-field="email_count"><?php echo htmlspecialchars($lead['email_count'] ?? 0); ?></td>
                                    <td contenteditable="true" data-field="call_count"><?php echo htmlspecialchars($lead['call_count'] ?? 0); ?></td>
                                    <td contenteditable="true" data-field="whatsapp_count"><?php echo htmlspecialchars($lead['whatsapp_count'] ?? 0); ?></td>
                                    <td><?php echo htmlspecialchars($lead['company_website'] ?? $lead['website_update'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($lead['personal_linkedin'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($lead['stand_size'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($lead['payment_method'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($lead['amount'] !== null ? $lead['amount'] : '-'); ?></td>
                                    <td><?php echo htmlspecialchars($lead['payment_status'] ?? '-'); ?></td>
                                    <td>
                                        <div class="sumup-input-container">
                                            <input type="text" 
                                                   class="sumup-input" 
                                                   id="sumup_<?php echo htmlspecialchars($lead['email']); ?>"
                                                   placeholder="Paste SumUp link..."
                                                   value="<?php echo htmlspecialchars($lead['sumup_custom_link'] ?? ''); ?>"
                                                   title="Paste custom SumUp discount link here"
                                                   onblur="saveSumUpLink('<?php echo htmlspecialchars($lead['email']); ?>', this)">
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        // ==================== GOOGLE SHEETS TAB CONFIGURATION ====================
        const sheetTabs = <?php echo GOOGLE_SHEET_TABS; ?>;
        const googleSheetId = "<?php echo GOOGLE_SHEET_ID; ?>";
        const googleOAuthClientId = "<?php echo GOOGLE_OAUTH_CLIENT_ID; ?>";
        const showFilterOptions = <?php echo json_encode(array_merge(['All Shows'], getShowNames())); ?>;
        const sheetTabsWithStats = ['sales_exhibitors','sales_speakers','sponsors','investor_pitch','partners_suppliers'];
        const _undoAvailableOnLoad = <?php echo json_encode($undoAvailable); ?>;
        const _undoTypeOnLoad = <?php echo json_encode($undoType); ?>;
        const currentShowFilters = {};

        function updateDashboardClock() {
            const timeEl = document.getElementById('navbarClockTime');
            if (!timeEl) return;

            const now = new Date();
            let hours = now.getHours();
            const minutes = String(now.getMinutes()).padStart(2, '0');
            const seconds = String(now.getSeconds()).padStart(2, '0');
            const suffix = hours >= 12 ? 'PM' : 'AM';
            hours = hours % 12 || 12;

            timeEl.textContent = `${hours}:${minutes}:${seconds} ${suffix}`;
        }

        updateDashboardClock();
        setInterval(updateDashboardClock, 1000);

        const themePickerButton = document.getElementById('themePickerButton');
        const themeDropdown = document.getElementById('themeDropdown');
        const themeOptions = document.querySelectorAll('.theme-option');

        function updateThemeUI(themeKey) {
            // Update active states
            themeOptions.forEach(btn => {
                btn.classList.remove('active');
                if (btn.dataset.theme === themeKey) {
                    btn.classList.add('active');
                }
            });
            if (themePickerButton && themePickerButton.tagName === 'BUTTON') {
                themePickerButton.classList.remove('active');
                themePickerButton.classList.add('active');
            }
        }

        function applyTheme(themeKey) {
            // Add smooth transition
            document.body.style.transition = 'background 0.3s ease, color 0.3s ease';
            
            document.body.classList.remove('theme-light', 'theme-warm', 'theme-dark');
            document.body.classList.add(`theme-${themeKey}`);
            localStorage.setItem('dashboardTheme', themeKey);
            
            updateThemeUI(themeKey);

            if (themePickerButton && themePickerButton.tagName === 'BUTTON') {
                const selectedLabel = Array.from(themeOptions).find(btn => btn.dataset.theme === themeKey)?.dataset.label || 'Theme';
                themePickerButton.title = `Current: ${selectedLabel} (Click to change)`;
                themePickerButton.style.transform = 'scale(1.1)';
                setTimeout(() => {
                    themePickerButton.style.transition = 'transform 0.3s ease';
                    themePickerButton.style.transform = 'scale(1)';
                }, 50);
            }
            
            // Remove transition after animation
            setTimeout(() => {
                document.body.style.transition = '';
            }, 300);
        }

        function loadTheme() {
            const savedTheme = localStorage.getItem('dashboardTheme') || 'light';
            applyTheme(savedTheme);
        }

        if (themePickerButton && themePickerButton.tagName === 'BUTTON') {
            themePickerButton.addEventListener('click', (event) => {
                event.stopPropagation();
                themeDropdown.classList.toggle('open');
                if (themeDropdown.classList.contains('open')) {
                    themePickerButton.style.transform = 'scale(0.95) rotate(45deg)';
                } else {
                    themePickerButton.style.transform = 'scale(1) rotate(0deg)';
                }
            });
        }

        // Preview theme without saving — reverts on mouseleave
        function previewTheme(key) {
            document.body.classList.remove('theme-light', 'theme-warm', 'theme-dark');
            document.body.classList.add('theme-' + key);
        }
        function revertToSavedTheme() {
            const saved = localStorage.getItem('dashboardTheme') || 'light';
            document.body.classList.remove('theme-light', 'theme-warm', 'theme-dark');
            document.body.classList.add('theme-' + saved);
        }

        themeOptions.forEach(button => {
            button.addEventListener('mouseenter', () => previewTheme(button.dataset.theme));
            button.addEventListener('mouseleave', revertToSavedTheme);
            button.addEventListener('click', () => {
                applyTheme(button.dataset.theme); // saves to localStorage
                if (themeDropdown) themeDropdown.classList.remove('open');
                if (themePickerButton && themePickerButton.tagName === 'BUTTON') {
                    themePickerButton.style.transform = 'scale(1) rotate(0deg)';
                }
            });
        });

        // Dot buttons in the user-menu — hover previews, click commits
        document.querySelectorAll('.theme-dot-btn').forEach(btn => {
            btn.addEventListener('mouseenter', () => previewTheme(btn.dataset.theme));
            btn.addEventListener('mouseleave', revertToSavedTheme);
            btn.addEventListener('click', () => {
                applyTheme(btn.dataset.theme); // saves to localStorage
                document.getElementById('userMenuDropdown')?.classList.remove('open');
            });
        });

        // Mark active dot on theme change
        function markActiveDot(themeKey) {
            document.querySelectorAll('.theme-dot-btn').forEach(b => {
                b.classList.toggle('active', b.dataset.theme === themeKey);
            });
        }
        const _origApply = applyTheme;
        applyTheme = function(key) { _origApply(key); markActiveDot(key); };
        markActiveDot(localStorage.getItem('dashboardTheme') || 'light');

        document.addEventListener('click', (event) => {
            if (themePickerButton && themeDropdown &&
                !themePickerButton.contains(event.target) && !themeDropdown.contains(event.target)) {
                themeDropdown.classList.remove('open');
                if (themePickerButton && themePickerButton.tagName === 'BUTTON') {
                    themePickerButton.style.transform = 'scale(1) rotate(0deg)';
                }
            }
        });

        loadTheme();

        // ==================== GOOGLE SHEETS AUTHENTICATION ====================
        let googleTokenClient = null;
        let lastTokenResponse = null;

        function initializeGoogleIdentityClient() {
            if (typeof google === 'undefined' || !google.accounts || !google.accounts.oauth2) {
                return;
            }

            googleTokenClient = google.accounts.oauth2.initTokenClient({
                client_id: googleOAuthClientId,
                scope: 'email profile',
                callback: handleGoogleTokenResponse,
            });
        }

        function handleGoogleTokenResponse(response) {
            lastTokenResponse = response || null;
            if (response && response.access_token) {
                showNotification('Google sign-in successful', 'success');
                // After successful auth, refresh the current sheet so the iframe reloads
                try { refreshSheetView(true); } catch (e) { console.warn('refreshSheetView not available yet'); }
            } else {
                showNotification('Google sign-in failed', 'error');
            }
        }

        function openGoogleAuthWindow() {
            // Ensure the client is initialized (some build variants re-order script loading)
            if (!googleTokenClient) {
                initializeGoogleIdentityClient();
            }

            if (!googleTokenClient) {
                showNotification('Google authentication is not available. Please reload the page.', 'error');
                return;
            }

            googleTokenClient.requestAccessToken({ prompt: 'consent' });
        }

        // Restore: reliably refresh the sheet iframe (preserves filters and forces reload)
        function refreshSheetView(isAfterAuth = false, tabKey = null) {
            const sheetKey = tabKey || document.querySelector('.sheets-container.active')?.id;
            if (!sheetKey) {
                if (!isAfterAuth) {
                    showNotification('Please select a sheet tab first', 'error');
                }
                return;
            }

            const activeSheet = document.getElementById(sheetKey);
            if (!activeSheet) {
                showNotification('Sheet container not found', 'error');
                return;
            }

            const wrapper = activeSheet.querySelector('.sheets-iframe-wrapper');
            if (!wrapper) {
                showNotification('Sheet container not found', 'error');
                return;
            }

            const sheetConfig = sheetTabs[sheetKey];
            if (!sheetConfig) {
                showNotification('Sheet configuration not found', 'error');
                return;
            }

            const sheetId = sheetConfig.spreadsheet_id || googleSheetId;

            if (isAfterAuth) {
                showNotification('Sheet access updated. Reloading sheet...', 'success');
            } else {
                showNotification('Refreshing sheet view...', 'success');
            }

            const timestamp = Date.now();
            const filterValue = currentShowFilters[sheetKey] || 'All Shows';
            const filterParam = filterValue && filterValue !== 'All Shows' ? `&showFilter=${encodeURIComponent(filterValue)}` : '';
            const iframeUrl = `https://docs.google.com/spreadsheets/d/${sheetId}/edit?usp=sharing#gid=${sheetConfig.gid}&t=${timestamp}${filterParam}`;

            const oldIframe = wrapper.querySelector('.sheets-iframe');
            if (oldIframe) oldIframe.remove();

            const newIframe = document.createElement('iframe');
            newIframe.id = `${sheetKey}-iframe`;
            newIframe.className = 'sheets-iframe';
            newIframe.src = iframeUrl;
            newIframe.setAttribute('allow', 'camera *; microphone *; geolocation *; encrypted-media *');
            newIframe.setAttribute('allowfullscreen', 'true');
            newIframe.setAttribute('webkitallowfullscreen', 'true');
            newIframe.setAttribute('mozallowfullscreen', 'true');
            newIframe.setAttribute('title', sheetConfig.label);

            wrapper.appendChild(newIframe);

            if (isAfterAuth) {
                setTimeout(() => {
                    showNotification('Sheet is now ready! You have full editing access.', 'success');
                }, 1000);
            }
        }

        // ==================== INITIALIZE SHEET CONTAINERS ====================
        function initializeSheetContainers() {
            const container = document.getElementById('sheetsContainer');
            if (!container) return;

            for (const [key, config] of Object.entries(sheetTabs)) {
                // Use the gid parameter to ensure only the specific sheet tab opens
                const sheetId = config.spreadsheet_id || googleSheetId;
                const iframeUrl = `https://docs.google.com/spreadsheets/d/${sheetId}/edit?usp=sharing#gid=${config.gid}`;
                const showStats = sheetTabsWithStats.includes(key);
                const statsSection = showStats ? `<div class="sheet-header-stats" id="${key}-stats"></div>` : '';
                const filterSection = showStats ? `<div class="sheet-header-filter" id="${key}-filter"></div>` : '';
                
                const sheetDiv = document.createElement('div');
                sheetDiv.id = key;
                sheetDiv.className = 'sheets-container';
                sheetDiv.innerHTML = `
                    <div class="sheet-header-row">
                        <div class="sheet-header-left">
                            <div class="sheet-header-name">${config.label}</div>
                            ${filterSection}
                        </div>
                        ${statsSection}
                    </div>
                    <div class="sheets-iframe-wrapper">
                        <iframe id="${key}-iframe" class="sheets-iframe" 
                                src="${iframeUrl}" 
                                allow="camera *; microphone *; geolocation *; encrypted-media *"
                                allowfullscreen="true" 
                                webkitallowfullscreen="true" 
                                mozallowfullscreen="true"
                                title="${config.label}">
                        </iframe>
                    </div>
                    <div style="padding: 10px; background: #f0f0f0; font-size: 12px; color: #666; text-align: center;">
                        💡 To switch sheets, use the sidebar menu • Only this sheet is visible
                    </div>
                `;
                container.appendChild(sheetDiv);
            }
        }

        // ==================== SIDEBAR NAVIGATION ====================
        let emailCampaignChartInstance = null;
        let emailCampaignClicksChartInstance = null;
        const emailCampaignData = <?php echo json_encode($campaignShowData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        function renderEmailCampaignCharts() {
            if (typeof Chart === 'undefined') {
                return;
            }

            const performanceCtx = document.getElementById('emailCampaignPerformanceChart');
            const clicksCtx = document.getElementById('emailCampaignClicksChart');
            if (!performanceCtx || !clicksCtx) {
                return;
            }

            if (emailCampaignChartInstance) {
                emailCampaignChartInstance.destroy();
            }
            if (emailCampaignClicksChartInstance) {
                emailCampaignClicksChartInstance.destroy();
            }

            const labels = emailCampaignData.map(item => item.name);
            const sentData = emailCampaignData.map(item => parseInt(item.sent));
            const conversionData = emailCampaignData.map(item => parseFloat(item.conversion_rate));
            const clicksData = emailCampaignData.map(item => parseInt(item.clicks));

            emailCampaignChartInstance = new Chart(performanceCtx, {
                type: 'bar',
                data: {
                    labels,
                    datasets: [
                        {
                            label: 'Emails Sent',
                            data: sentData,
                            backgroundColor: '#2563eb',
                            borderRadius: 8
                        },
                        {
                            label: 'Conversion Rate (%)',
                            data: conversionData,
                            backgroundColor: '#16a34a',
                            borderRadius: 8,
                            yAxisID: 'y1'
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { position: 'bottom' } },
                    scales: {
                        x: { grid: { display: false } },
                        y: { beginAtZero: true, ticks: { precision: 0 } },
                        y1: { position: 'right', beginAtZero: true, max: 12, ticks: { precision: 1 } }
                    }
                }
            });

            emailCampaignClicksChartInstance = new Chart(clicksCtx, {
                type: 'bar',
                data: {
                    labels,
                    datasets: [{
                        label: 'Total Clicks',
                        data: clicksData,
                        backgroundColor: '#f59e0b',
                        borderRadius: 8
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    indexAxis: 'y',
                    plugins: { legend: { display: false } },
                    scales: { x: { beginAtZero: true, ticks: { precision: 0 } } }
                }
            });
        }

        function filterCampaignLeadsTable() {
            const input = document.getElementById('campaignLeadsSearch');
            const rows = document.querySelectorAll('#campaignLeadsTableBody tr[data-campaign-lead-row]');
            if (!input || !rows.length) return;

            const searchTerms = input.value
                .toLowerCase()
                .split(',')
                .map(term => term.trim())
                .filter(Boolean);

            rows.forEach(row => {
                const rowText = row.textContent.toLowerCase();
                const matches = searchTerms.length === 0 || searchTerms.every(term => rowText.includes(term));
                row.style.display = matches ? '' : 'none';
            });
        }

        function initEmailCampaignDashboard() {
            const cards = document.querySelectorAll('.campaign-show-card');
            if (!cards.length) return;

            cards.forEach(card => {
                card.addEventListener('click', () => {
                    const showName = card.dataset.showName;
                    cards.forEach(item => item.classList.toggle('selected', item.dataset.showName === showName));
                    document.getElementById('campaignMetricSent').textContent = emailCampaignData.reduce((sum, item) => sum + item.sent, 0).toLocaleString();
                    document.getElementById('campaignMetricToday').textContent = emailCampaignData.reduce((sum, item) => sum + item.sent_today, 0).toLocaleString();
                    document.getElementById('campaignMetricConversion').textContent = `${(emailCampaignData.reduce((sum, item) => sum + item.conversion_rate, 0) / emailCampaignData.length).toFixed(1)}%`;
                    document.getElementById('campaignMetricBounce').textContent = `${(emailCampaignData.reduce((sum, item) => sum + item.bounce_rate, 0) / emailCampaignData.length).toFixed(1)}%`;
                });
            });

            const searchInput = document.getElementById('campaignLeadsSearch');
            if (searchInput && !searchInput.dataset.bound) {
                searchInput.addEventListener('input', filterCampaignLeadsTable);
                searchInput.dataset.bound = 'true';
            }
            renderEmailCampaignCharts();
        }

        function initSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const hamburger = document.getElementById('hamburgerBtn');
            
            hamburger.addEventListener('click', (event) => {
                event.stopPropagation();
                sidebar.classList.toggle('open');
                overlay.classList.toggle('visible');
                hamburger.classList.toggle('active');
                hamburger.setAttribute('aria-label', sidebar.classList.contains('open') ? 'Close menu' : 'Open menu');
            });
            
            overlay.addEventListener('click', () => {
                sidebar.classList.remove('open');
                overlay.classList.remove('visible');
                hamburger.classList.remove('active');
                hamburger.setAttribute('aria-label', 'Open menu');
            });

            document.addEventListener('click', (event) => {
                if (!hamburger.contains(event.target) && !sidebar.contains(event.target)) {
                    if (sidebar.classList.contains('open')) {
                        sidebar.classList.remove('open');
                        overlay.classList.remove('visible');
                    }
                    if (hamburger.classList.contains('active')) {
                        hamburger.classList.remove('active');
                        hamburger.setAttribute('aria-label', 'Open menu');
                    }
                }
            });

            // Populate sidebar with sheet tabs under Sales Management
            const salesSubmenu = document.getElementById('salesSubmenu');
            if (salesSubmenu) {
                salesSubmenu.innerHTML = '';
                const excludedSheetTabs = ['speaker_execution', 'exhibitors', 'speakers', 'email_campaigns', 'sms_campaigns'];
                for (const [key, config] of Object.entries(sheetTabs)) {
                    if (excludedSheetTabs.includes(key)) {
                        continue;
                    }
                    const item = document.createElement('div');
                    item.className = 'sidebar-item';
                    item.textContent = config.label;
                    item.dataset.tab = key;
                    item.onclick = () => {
                        showSheetTab(key);
                        closeSidebar();
                    };
                    salesSubmenu.appendChild(item);
                }
            }
        }

        function toggleSidebarCategory(header) {
            const category = header.closest('.sidebar-category');
            if (!category) return;
            category.classList.toggle('open');
        }

        function openExternalLink(element) {
            const url = element.dataset.url;
            if (!url) return;
            window.open(url, '_blank');
            closeSidebar();
        }

        function closeSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const hamburger = document.getElementById('hamburgerBtn');
            sidebar.classList.remove('open');
            overlay.classList.remove('visible');
            if (hamburger) {
                hamburger.classList.remove('active');
                hamburger.setAttribute('aria-label', 'Open menu');
            }
        }

        function setSheetMode(enabled) {
            document.body.classList.toggle('sheet-mode', enabled);
        }

        function showHomeView() {
            // Hide all sheets and campaign views
            document.querySelectorAll('.sheets-container').forEach(el => {
                el.classList.remove('active');
            });
            const emailCampaignsView = document.getElementById('emailCampaignsView');
            if (emailCampaignsView) emailCampaignsView.style.display = 'none';
            // Show dashboard view
            document.getElementById('dashboardView').style.display = 'block';
            document.getElementById('mainHeader').style.display = 'none';
            document.getElementById('listView').style.display = 'none';
            document.getElementById('dashboardStats').style.display = 'none';
            
            setSheetMode(false);
            
            // Update sidebar active state
            updateSidebarActive(null);
            closeSidebar();
            
            // Load initial dashboard data
            loadDashboardData();
        }

        function showSheetTab(tabKey) {
            // Hide dashboard views and sheet controls
            const dashboardView = document.getElementById('dashboardView');
            if (dashboardView) {
                dashboardView.style.display = 'none';
            }
            const listView = document.getElementById('listView');
            if (listView) {
                listView.style.display = 'none';
            }
            const mainHeader = document.getElementById('mainHeader');
            if (mainHeader) {
                mainHeader.style.display = 'none';
            }
            const dashboardStats = document.getElementById('dashboardStats');
            if (dashboardStats) {
                dashboardStats.style.display = 'none';
            }
            const emailCampaignsView = document.getElementById('emailCampaignsView');
            if (emailCampaignsView) emailCampaignsView.style.display = 'none';
            // Hide all sheets first
            document.querySelectorAll('.sheets-container').forEach(el => {
                el.classList.remove('active');
            });

            if (tabKey === 'email_campaigns') {
                if (emailCampaignsView) {
                    emailCampaignsView.style.display = 'block';
                    setSheetMode(true);
                    initEmailCampaignDashboard();
                }
                updateSidebarActive(tabKey);
                closeSidebar();
                return;
            }
            
            // Show the selected sheet
            const container = document.getElementById(tabKey);
            if (container) {
                container.classList.add('active');
                setSheetMode(true);
                renderSheetFilter(tabKey);
                fetchAndRenderSheetStats(tabKey);
                refreshSheetView(false, tabKey);
            }
            
            // Update sidebar active state
            updateSidebarActive(tabKey);
            closeSidebar();
        }

        function updateSidebarActive(activeKey) {
            const items = document.querySelectorAll('.sidebar-item');
            items.forEach((item, index) => {
                item.classList.remove('active');
                
                if (activeKey === null && index === 0) {
                    item.classList.add('active');
                } else if (activeKey && item.dataset.tab === activeKey) {
                    item.classList.add('active');
                }
            });
        }

        // ==================== LEAD MANAGEMENT FUNCTIONS ====================
        async function incrementField(email, action, button) {
            button.disabled = true;
            const form = new FormData();
            form.append('action', action);
            form.append('email', email);
            
            try {
                const response = await fetch('staff-dashboard.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: form
                });
                
                const data = await response.json();
                if (data.status === 'success') {
                    showNotification('Updated successfully', 'success');
                    location.reload();
                } else {
                    showNotification('Error: ' + data.message, 'error');
                }
            } catch (e) {
                showNotification('Network error', 'error');
                console.error(e);
            } finally {
                button.disabled = false;
            }
        }

        async function saveSumUpLink(email, input) {
            const link = input.value.trim();
            if (!email) {
                showNotification('Please add an email and save the lead before setting the SumUp link.', 'error');
                return;
            }

            input.disabled = true;
            const form = new FormData();
            form.append('action', 'save_sumup_link');
            form.append('email', email);
            form.append('sumup_link', link);
            
            try {
                const response = await fetch('staff-dashboard.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: form
                });
            
                const data = await response.json();
                if (data.status === 'success') {
                    showNotification('SumUp link saved', 'success');
                } else {
                    showNotification('Error: ' + data.message, 'error');
                }
            } catch (e) {
                showNotification('Network error', 'error');
                console.error(e);
            } finally {
                input.disabled = false;
            }
        }

        async function toggleLeadFormBubble(button, event = null) {
            if (event && typeof event.stopPropagation === 'function') {
                event.stopPropagation();
            }

            const td = button.closest('td');
            if (!td) return;

            const bubble = td.querySelector('.lead-form-bubble');
            if (!bubble) return;

            const isOpen = !bubble.classList.contains('hidden');
            closeAllLeadFormBubbles();
            if (isOpen) {
                return;
            }

            const email = button.dataset.email;
            if (!email) {
                bubble.innerHTML = '<div class="lead-form-loading">Email address missing for this lead.</div>';
                bubble.classList.remove('hidden');
                return;
            }

            bubble.innerHTML = '<div class="lead-form-loading">Loading registration details…</div>';
            bubble.classList.remove('hidden');
            button.disabled = true;

            try {
                const data = await fetchLeadRegistrationDetails(email);
                if (data.status !== 'success') {
                    bubble.innerHTML = '<div class="lead-form-loading">Unable to load details: ' + (data.message || 'Unknown error') + '</div>';
                    return;
                }

                bubble.innerHTML = renderLeadFormDetails(data.lead);
            } catch (e) {
                console.error(e);
                bubble.innerHTML = '<div class="lead-form-loading">Network error loading details.</div>';
            } finally {
                button.disabled = false;
            }
        }

        async function fetchLeadRegistrationDetails(email) {
            const form = new FormData();
            form.append('action', 'fetch_lead_registration');
            form.append('email', email);

            const response = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });
            return response.json();
        }

        function renderLeadFormDetails(lead) {
            let extraCrmData = {};
            if (lead.every_catch_crm) {
                try {
                    const parsed = JSON.parse(lead.every_catch_crm);
                    if (parsed && typeof parsed === 'object') {
                        extraCrmData = parsed;
                    }
                } catch (err) {
                    // Not valid JSON or not parseable, ignore
                }
            }

            const getLeadValue = (key) => {
                if (lead[key] !== undefined && lead[key] !== null && String(lead[key]).trim() !== '') {
                    return String(lead[key]).trim();
                }
                if (extraCrmData[key] !== undefined && extraCrmData[key] !== null && String(extraCrmData[key]).trim() !== '') {
                    return String(extraCrmData[key]).trim();
                }
                return '';
            };

            const coreFields = [
                ['Name', `${getLeadValue('first_name') || ''} ${getLeadValue('last_name') || ''}`.trim() || '-'],
                ['Email', getLeadValue('email') || '-'],
                ['Mobile', getLeadValue('mobile') || '-'],
                ['Company', getLeadValue('company_name') || '-'],
                ['Designation', getLeadValue('designation') || '-'],
                ['Role / Interest', getLeadValue('interested_in') || '-'],
                ['Show', getLeadValue('show_name') || '-'],
                ['Lead Source', getLeadValue('lead_source') || '-'],
                ['Eventbrite ID', getLeadValue('eventbrite_update') || '-'],
                ['CRM Lead ID', getLeadValue('crm_lead_id') || '-'],
                ['Personal LinkedIn', getLeadValue('personal_linkedin') || '-'],
                ['Company LinkedIn', getLeadValue('company_linkedin') || '-'],
                ['Payment Status', getLeadValue('payment_status') || '-'],
                ['SumUp Link', getLeadValue('sumup_custom_link') || '-']
            ];

            const extraFieldKeys = [
                ['Exhibitor Full Name', 'exhibitor_full_name'],
                ['Exhibitor Company Name', 'exhibitor_company_name'],
                ['Exhibitor Email', 'exhibitor_email'],
                ['Exhibitor Phone', 'exhibitor_phone'],
                ['Exhibitor Country Code', 'exhibitor_phone_cc'],
                ['Exhibitor Website', 'exhibitor_website'],
                ['Exhibitor Location Interest', 'exhibitor_location_interest'],
                ['Exhibitor Logo URL', 'exhibitor_logo'],
                ['Speaker First Name', 'speaker_first_name'],
                ['Speaker Last Name', 'speaker_last_name'],
                ['Speaker Email', 'speaker_email'],
                ['Speaker Phone', 'speaker_phone'],
                ['Speaker Country Code', 'speaker_phone_cc'],
                ['Speaker LinkedIn', 'speaker_linkedin'],
                ['Speaker Business Name', 'speaker_business_name'],
                ['Speaker Corporate Title', 'speaker_corporate_title'],
                ['Speaker Business Page', 'speaker_business_page'],
                ['Speaker Experience', 'speaker_experience'],
                ['Speaker Experience Range', 'speaker_experience_range'],
                ['Speaker Talk Title', 'speaker_talk_title'],
                ['Speaker Talk Description', 'speaker_talk_description'],
                ['Speaker Business Profile', 'speaker_business_profile'],
                ['Speaker Bio', 'speaker_bio'],
                ['Speaker Takeaway', 'speaker_takeaway'],
                ['Seminar Speaker First Name', 'seminar_speaker_first_name'],
                ['Seminar Speaker Last Name', 'seminar_speaker_last_name'],
                ['Seminar Speaker Email', 'seminar_speaker_email'],
                ['Seminar Speaker Phone', 'seminar_speaker_phone'],
                ['Seminar Speaker Country Code', 'seminar_speaker_phone_cc'],
                ['Seminar Speaker LinkedIn', 'seminar_speaker_linkedin'],
                ['Seminar Speaker Business Name', 'seminar_speaker_business_name'],
                ['Seminar Speaker Corporate Title', 'seminar_speaker_corporate_title'],
                ['Seminar Speaker Business Page', 'seminar_speaker_business_page'],
                ['Seminar Speaker Experience', 'seminar_speaker_experience'],
                ['Seminar Speaker Talk Title', 'seminar_speaker_talk_title'],
                ['Seminar Speaker Talk Description', 'seminar_speaker_talk_description'],
                ['Seminar Speaker Business Profile', 'seminar_speaker_business_profile'],
                ['Seminar Speaker Bio', 'seminar_speaker_bio'],
                ['Seminar Speaker Takeaway', 'seminar_speaker_takeaway'],
                ['Workshop Speaker First Name', 'workshop_speaker_first_name'],
                ['Workshop Speaker Last Name', 'workshop_speaker_last_name'],
                ['Workshop Speaker Email', 'workshop_speaker_email'],
                ['Workshop Speaker Phone', 'workshop_speaker_phone'],
                ['Workshop Speaker Country Code', 'workshop_speaker_phone_cc'],
                ['Workshop Speaker LinkedIn', 'workshop_speaker_linkedin'],
                ['Workshop Speaker Business Name', 'workshop_speaker_business_name'],
                ['Workshop Speaker Corporate Title', 'workshop_speaker_corporate_title'],
                ['Workshop Speaker Business Page', 'workshop_speaker_business_page'],
                ['Workshop Speaker Experience', 'workshop_speaker_experience'],
                ['Workshop Speaker Talk Title', 'workshop_speaker_talk_title'],
                ['Workshop Speaker Talk Description', 'workshop_speaker_talk_description'],
                ['Workshop Speaker Business Profile', 'workshop_speaker_business_profile'],
                ['Workshop Speaker Bio', 'workshop_speaker_bio'],
                ['Workshop Speaker Takeaway', 'workshop_speaker_takeaway'],
                ['Panelist First Name', 'panelist_first_name'],
                ['Panelist Last Name', 'panelist_last_name'],
                ['Panelist Email', 'panelist_email'],
                ['Panelist Phone', 'panelist_phone'],
                ['Panelist LinkedIn', 'panelist_linkedin'],
                ['Panelist Business Name', 'panelist_business_name'],
                ['Panelist Corporate Title', 'panelist_corporate_title'],
                ['Panelist Business Page', 'panelist_business_page'],
                ['Panelist Experience', 'panelist_experience'],
                ['Panelist Talk Title', 'panelist_talk_title'],
                ['Panelist Talk Description', 'panelist_talk_description'],
                ['Panelist Business Profile', 'panelist_business_profile'],
                ['Panelist Bio', 'panelist_bio'],
                ['Panelist Takeaway', 'panelist_takeaway'],
                ['Investor First Name', 'investor_first_name'],
                ['Investor Last Name', 'investor_last_name'],
                ['Investor Email', 'investor_email'],
                ['Investor Phone', 'investor_phone'],
                ['Investor Country Code', 'investor_phone_cc'],
                ['Investor LinkedIn', 'investor_linkedin'],
                ['Investor Business Name', 'investor_business_name'],
                ['Investor Business Page', 'investor_business_page'],
                ['Investor Business Profile', 'investor_business_profile'],
                ['Investment Amount', 'investor_amount'],
                ['Investor Proposal', 'investor_proposal'],
                ['Investor Pitch Value', 'investor_pitch_value'],
                ['Use of Investment', 'investor_use_investment'],
                ['Partner First Name', 'partner_first_name'],
                ['Partner Last Name', 'partner_last_name'],
                ['Partner Email', 'partner_email'],
                ['Partner Phone', 'partner_phone'],
                ['Partner LinkedIn', 'partner_linkedin'],
                ['Partner Business Name', 'partner_business_name'],
                ['Partner Services', 'partner_services'],
                ['Sponsor First Name', 'sponsor_first_name'],
                ['Sponsor Last Name', 'sponsor_last_name'],
                ['Sponsor Email', 'sponsor_email'],
                ['Sponsor Phone', 'sponsor_phone'],
                ['Sponsor Business Name', 'sponsor_business_name'],
                ['Sponsor Objective', 'sponsor_objective'],
                ['Member First Name', 'member_first_name'],
                ['Member Last Name', 'member_last_name'],
                ['Member Job Title', 'member_job_title'],
                ['Member Company Name', 'member_company_name'],
                ['Member Phone', 'member_phone'],
                ['Member Email', 'member_email'],
                ['Member LinkedIn', 'member_linkedin']
            ];

            const formatFieldValue = (key) => {
                if (key.endsWith('_phone') && lead[key] === undefined) {
                    return '-';
                }
                return String(lead[key] ?? '').trim();
            };

            const allFields = basicFields => basicFields.filter(([label, value]) => value !== undefined && value !== null && String(value).trim() !== '');

            let html = '<h4>Registration form details</h4>';

            const renderRows = (items) => {
                return items.map(([label, value]) => `<div class="lead-form-row"><span><strong>${label}</strong></span><span>${escapeHtml(String(value || '-'))}</span></div>`).join('');
            };

            html += renderRows(allFields(coreFields));

            const extraFields = extraFieldKeys
                .map(([label, key]) => [label, getLeadValue(key)])
                .filter(([label, value]) => value !== undefined && value !== null && String(value).trim() !== '');

            if (extraFields.length) {
                html += '<div class="lead-form-row" style="margin-top:10px;"><span><strong>Specific Registration Fields</strong></span><span></span></div>';
                html += renderRows(extraFields);
            }

            if (lead.comments) {
                html += `<div class="lead-form-row"><span><strong>Comments</strong></span><span>${escapeHtml(lead.comments)}</span></div>`;
            }

            const registrationSource = lead.eventbrite_update
                ? 'Eventbrite Registration'
                : lead.crm_lead_id
                    ? 'Customer Profile / Account Registration'
                    : lead.lead_source
                        ? lead.lead_source
                        : 'Unknown';

            html += `<div class="lead-form-source">Registered via: ${escapeHtml(registrationSource)}</div>`;

            if (lead.every_catch_crm) {
                html += `<div class="lead-form-row" style="margin-top:10px;"><span><strong>CRM Raw Data</strong></span><span>${escapeHtml(lead.every_catch_crm)}</span></div>`;
            }

            return html;
        }

        function closeAllLeadFormBubbles() {
            document.querySelectorAll('.lead-form-bubble').forEach(el => el.classList.add('hidden'));
        }

        function escapeHtml(value) {
            return String(value || '').replace(/[&<>"]/g, tag => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;'
            }[tag]));
        }

        function renderSheetFilter(tabKey) {
            const filterContainer = document.getElementById(`${tabKey}-filter`);
            if (!filterContainer) return;

            const showFilter = currentShowFilters[tabKey] || 'All Shows';
            filterContainer.innerHTML = '';

            const label = document.createElement('span');
            label.className = 'sheet-filter-label';
            label.textContent = 'Filter by show:';

            const select = document.createElement('select');
            select.className = 'sheet-filter-select';

            // temporary loading option
            const loadingOpt = document.createElement('option');
            loadingOpt.textContent = 'Loading shows…';
            loadingOpt.value = '';
            select.appendChild(loadingOpt);

            filterContainer.appendChild(label);
            filterContainer.appendChild(select);

            // Fetch distinct shows from server for this tab
            (async () => {
                try {
                    const form = new FormData();
                    form.append('action', 'fetch_sheet_shows');
                    form.append('tab', tabKey);

                    const resp = await fetch('staff-dashboard.php', {
                        method: 'POST',
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        body: form
                    });
                    const json = await resp.json();
                    let options = [];
                    if (json.status === 'success' && Array.isArray(json.shows)) {
                        options = ['All Shows', ...json.shows];
                    } else {
                        options = showFilterOptions;
                    }

                    // populate select
                    select.innerHTML = '';
                    options.forEach(optionValue => {
                        const option = document.createElement('option');
                        option.value = optionValue;
                        option.textContent = optionValue;
                        if ((currentShowFilters[tabKey] || 'All Shows') === optionValue) {
                            option.selected = true;
                        }
                        select.appendChild(option);
                    });

                    select.addEventListener('change', () => {
                        currentShowFilters[tabKey] = select.value;
                        fetchAndRenderSheetStats(tabKey);
                        refreshSheetView(false, tabKey);
                    });
                } catch (e) {
                    // fallback: populate from server-provided static list if fetch fails
                    select.innerHTML = '';
                    (showFilterOptions || ['All Shows']).forEach(optionValue => {
                        const option = document.createElement('option');
                        option.value = optionValue;
                        option.textContent = optionValue;
                        if ((currentShowFilters[tabKey] || 'All Shows') === optionValue) {
                            option.selected = true;
                        }
                        select.appendChild(option);
                    });
                    select.addEventListener('change', () => {
                        currentShowFilters[tabKey] = select.value;
                        fetchAndRenderSheetStats(tabKey);
                        refreshSheetView(false, tabKey);
                    });
                }
            })();
        }

        function showNotification(message, type = 'success') {
            const notification = document.getElementById('uiNotification');
            notification.textContent = message;
            notification.className = 'ui-notification visible ' + type;
            setTimeout(() => {
                notification.classList.remove('visible');
            }, 3000);
        }

        function logout() {
            if (confirm('Are you sure you want to logout?')) {
                window.location.href = './logout.php';
            }
        }

        // ── User menu ────────────────────────────────────────────
        function toggleUserMenu(e) {
            if (e) e.stopPropagation();
            const dd = document.getElementById('userMenuDropdown');
            dd.classList.toggle('open');
        }

        function toggleThemePanel(e) { /* dots are always visible — no toggle needed */ }

        // openUserProfile is defined in the profile drawer script block below

        function openAccountSettings() {
            document.getElementById('userMenuDropdown').classList.remove('open');
            document.getElementById('acctDrawer').classList.add('open');
            document.getElementById('acctDrawerBackdrop').classList.add('open');
            document.body.style.overflow = 'hidden';
            loadAccountSettings();
        }

        // Close menu on outside click
        document.addEventListener('click', (e) => {
            const wrapper = document.getElementById('userMenuWrapper');
            if (wrapper && !wrapper.contains(e.target)) {
                document.getElementById('userMenuDropdown')?.classList.remove('open');
            }
        });

        // Close user menu after a theme is chosen
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('#userMenuThemePanel .theme-option').forEach(btn => {
                btn.addEventListener('click', () => {
                    document.getElementById('userMenuDropdown').classList.remove('open');
                });
            });
        });

        // Fetch sheet stats (background color based) and render compact mini cards
        async function fetchAndRenderSheetStats(tabKey) {
            const statsContainer = document.getElementById(`${tabKey}-stats`);
            if (!statsContainer) return;
            statsContainer.innerHTML = '';

            if (!sheetTabsWithStats.includes(tabKey)) {
                // Nothing to show for other tabs
                return;
            }

            // Show loading placeholder
            statsContainer.innerHTML = '<div style="padding:8px;color:#666;font-size:13px;">Loading stats…</div>';

            try {
                const form = new FormData();
                form.append('action', 'fetch_sheet_stats');
                form.append('tab', tabKey);
                const showFilter = currentShowFilters[tabKey] || 'All Shows';
                if (showFilter && showFilter !== 'All Shows') {
                    form.append('show_filter', showFilter);
                }

                const resp = await fetch('staff-dashboard.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: form
                });
                const json = await resp.json();

                if (json.status !== 'success') {
                    statsContainer.innerHTML = `<div style="padding:8px;color:#b91c1c;font-size:13px;">${json.message || 'Unable to load stats'}</div>`;
                    return;
                }

                const d = json.data;
                const totalStat = document.createElement('div');
                totalStat.className = 'sheet-header-stat-card total';
                totalStat.innerHTML = `<span class="label">Total Leads:</span><span class="value">${d.total}</span>`;

                const meetingsStat = document.createElement('div');
                meetingsStat.className = 'sheet-header-stat-card meetings';
                meetingsStat.innerHTML = `<span class="label">Meeting Booked:</span><span class="value">${d.meetings}</span>`;

                const happyStat = document.createElement('div');
                happyStat.className = 'sheet-header-stat-card happy';
                happyStat.innerHTML = `<span class="label">Quotation Sent:</span><span class="value">${d.happy}</span>`;

                const confirmedStat = document.createElement('div');
                confirmedStat.className = 'sheet-header-stat-card confirmed';
                confirmedStat.innerHTML = `<span class="label">Deal Confirmed:</span><span class="value">${d.confirmed}</span>`;

                statsContainer.innerHTML = '';
                statsContainer.appendChild(totalStat);
                statsContainer.appendChild(meetingsStat);
                statsContainer.appendChild(happyStat);
                statsContainer.appendChild(confirmedStat);

                // Animate the numeric values with a medium speed count-up
                try {
                    const totalEl = totalStat.querySelector('.value');
                    const meetingsEl = meetingsStat.querySelector('.value');
                    const happyEl = happyStat.querySelector('.value');
                    const confirmedElVal = confirmedStat.querySelector('.value');
                    animateCount(totalEl, 0, parseInt(d.total || 0), 900);
                    animateCount(meetingsEl, 0, parseInt(d.meetings || 0), 900);
                    animateCount(happyEl, 0, parseInt(d.happy || 0), 900);
                    animateCount(confirmedElVal, 0, parseInt(d.confirmed || 0), 900);
                } catch (e) {
                    // ignore animation errors
                }

            } catch (e) {
                console.error(e);
                statsContainer.innerHTML = '<div style="padding:8px;color:#b91c1c;font-size:13px;">Error loading stats</div>';
            }
        }

        // ==================== NEW DASHBOARD FUNCTIONS ====================
        const userCanSeeRevenue = <?= $canSeeRevenue ? 'true' : 'false' ?>;
        let currentPage = 1;
        let leadsPerPage = 5;
        let currentRole = '<?php echo strtolower(htmlspecialchars($selectedRole, ENT_QUOTES, 'UTF-8')); ?>';
        let currentShow = '';
        let funnelChartInstance = null;
        let sourcesChartInstance = null;
        let revenueSourcesChartInstance = null;
        let statusDonutChartInstance = null;
        let bottleneckChartInstance = null;
        let activityOutcomeChartInstance = null;

        let activeFilterCategory = 'assignedTo';
        const dashboardFilterState = {
            assignedTo: [],
            leadSource: [],
            status: [],
            paymentMethod: []
        };
        const dashboardFilterOptions = {
            assignedTo: <?php echo json_encode($distinctAssignedTos, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            leadSource: <?php echo json_encode($distinctLeadSources, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            status: <?php echo json_encode($distinctStatuses, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            paymentMethod: <?php echo json_encode($distinctPaymentMethods, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
        };
        const showCarouselMeta = <?php echo json_encode(getShowMetadataMap(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const showTitleColors = <?php echo json_encode(getShowTitleColorMap(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        
        function appendFilterValuesToForm(form) {
            const filterKeyMap = {
                assignedTo: 'assigned_to[]',
                leadSource: 'lead_source[]',
                status: 'status[]',
                paymentMethod: 'payment_method[]'
            };

            Object.entries(dashboardFilterState).forEach(([category, values]) => {
                const key = filterKeyMap[category] || `${category}[]`;
                values.forEach(value => form.append(key, value));
            });
        }

        function syncStatusDropdownWithFilterState() {
            const statusSelect = document.getElementById('statusFilter');
            if (!statusSelect) return;
            if (dashboardFilterState.status.length === 1) {
                statusSelect.value = dashboardFilterState.status[0];
            } else {
                statusSelect.value = '';
            }
            updateStatusFilterPillLabel();
        }

        function updateStatusFilterPillLabel() {
            const statusPill = document.querySelector('.filter-category-pill[data-category="status"]');
            if (!statusPill) return;
            const selected = dashboardFilterState.status;
            if (selected.length === 1) {
                statusPill.textContent = `Status: ${selected[0]}`;
            } else if (selected.length > 1) {
                statusPill.textContent = `Status (${selected.length})`;
            } else {
                statusPill.textContent = 'Status';
            }
        }

        function getSelectedStatusForChart() {
            if (dashboardFilterState.status.length !== 1) {
                return '';
            }
            return normalizeLeadStatus(dashboardFilterState.status[0]);
        }

        function positionFilterDropdownPanel(category) {
            const dropdownPanel = document.getElementById('filterDropdownPanel');
            const activePill = document.querySelector(`.filter-category-pill[data-category="${category}"]`);
            const wrapper = document.querySelector('.filter-dropdown-wrapper');
            if (!dropdownPanel || !activePill || !wrapper) return;
            const pillRect = activePill.getBoundingClientRect();
            const wrapperRect = wrapper.getBoundingClientRect();
            const leftOffset = Math.max(0, pillRect.left - wrapperRect.left);
            dropdownPanel.style.left = `${leftOffset}px`;
            dropdownPanel.style.minWidth = `${Math.max(activePill.offsetWidth, 260)}px`;
        }

        function toggleFilterDropdown(category) {
            const dropdownPanel = document.getElementById('filterDropdownPanel');
            const dropdownHeader = document.getElementById('filterDropdownHeader');
            const isOpen = dropdownPanel && dropdownPanel.classList.contains('open');
            if (activeFilterCategory === category && isOpen) {
                dropdownPanel.classList.remove('open');
                return;
            }
            activeFilterCategory = category;
            document.querySelectorAll('.filter-category-pill').forEach(pill => {
                pill.classList.toggle('active', pill.dataset.category === category);
            });
            if (dropdownHeader) {
                dropdownHeader.textContent = category === 'assignedTo' ? 'Assigned To' : category === 'leadSource' ? 'Lead Source' : category === 'paymentMethod' ? 'Payment Method' : 'Status';
            }
            const clearBtn = document.querySelector('.filter-clear-btn');
            if (clearBtn) {
                clearBtn.dataset.clear = category;
            }
            if (dropdownPanel) {
                dropdownPanel.classList.add('open');
                positionFilterDropdownPanel(category);
            }
            renderFilterOptions(category);
        }

        function renderFilterOptions(category) {
            const container = document.getElementById('filterDropdownOptions');
            if (!container) return;
            container.innerHTML = '';

            const options = dashboardFilterOptions[category] || [];
            if (!options.length) {
                const empty = document.createElement('div');
                empty.className = 'filter-no-options';
                empty.textContent = 'No options available.';
                container.appendChild(empty);
                return;
            }

            options.forEach(option => {
                const item = document.createElement('label');
                item.className = 'filter-option-pill';
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.checked = dashboardFilterState[category].includes(option);
                checkbox.className = 'filter-option-checkbox';
                checkbox.addEventListener('change', () => {
                    toggleFilterOption(category, option);
                });
                const tick = document.createElement('span');
                tick.className = 'filter-option-tick';
                tick.textContent = dashboardFilterState[category].includes(option) ? '✔️' : '';
                const text = document.createElement('span');
                text.textContent = option || 'Unknown';
                item.appendChild(checkbox);
                item.appendChild(tick);
                item.appendChild(text);
                container.appendChild(item);
            });
        }

        function toggleFilterOption(category, option) {
            const selected = dashboardFilterState[category];
            const index = selected.indexOf(option);
            if (index === -1) {
                selected.push(option);
            } else {
                selected.splice(index, 1);
            }
            renderFilterOptions(category);
            if (category === 'status') {
                syncStatusDropdownWithFilterState();
            }
            loadDashboardData();
        }

        function clearFilterCategory(category) {
            dashboardFilterState[category] = [];
            renderFilterOptions(category);
            if (category === 'status') {
                syncStatusDropdownWithFilterState();
            }
            loadDashboardData();
        }

        function initializeDashboardFilters() {
            document.querySelectorAll('.filter-category-pill').forEach(pill => {
                pill.addEventListener('click', () => {
                    toggleFilterDropdown(pill.dataset.category);
                });
            });

            document.querySelectorAll('.filter-clear-btn').forEach(button => {
                button.addEventListener('click', () => {
                    const category = button.dataset.clear || activeFilterCategory;
                    clearFilterCategory(category);
                });
            });

            document.body.addEventListener('click', (event) => {
                const dropdownPanel = document.getElementById('filterDropdownPanel');
                const clickTarget = event.target;
                const isClickInside = clickTarget && (
                    dropdownPanel?.contains(clickTarget) ||
                    clickTarget.closest('.dashboard-filter-bar')
                );
                if (!isClickInside) {
                    closeFilterDropdown();
                }
            });

            document.querySelectorAll('.filter-category-pill').forEach(pill => {
                pill.classList.toggle('active', pill.dataset.category === activeFilterCategory);
            });
            syncStatusDropdownWithFilterState();
        }

        function appendDashboardFilterParams(form) {
            Object.entries(dashboardFilterState).forEach(([category, values]) => {
                const key = `${category}_filters`;
                values.forEach(value => form.append(key, value));
            });
        }

        function buildFilterQueryString() {
            return Object.entries(dashboardFilterState)
                .flatMap(([category, values]) => values.map(value => `${encodeURIComponent(category)}_filters[]=${encodeURIComponent(value)}`))
                .join('&');
        }

        function updateDashboardFiltersFromPanel() {
            // placeholder for a future sync if needed
        }

        function closeFilterDropdown() {
            const dropdownPanel = document.getElementById('filterDropdownPanel');
            if (dropdownPanel) dropdownPanel.classList.remove('open');
        }

        function normalizeRoleValue(value) {
            const normalized = String(value || '').trim().toLowerCase();
            if (normalized === 'exhibitors' || normalized === 'exhibitor') return 'exhibitors';
            if (normalized === 'speakers' || normalized === 'speaker') return 'speakers';
            if (normalized === 'investors' || normalized === 'investor' || normalized === 'pitch investors' || normalized === 'pitch investor') return 'investors';
            if (normalized === 'sponsors' || normalized === 'sponsor') return 'sponsors';
            if (normalized === 'partners' || normalized === 'partner') return 'partners';
            if (normalized === 'members' || normalized === 'member') return 'members';
            return 'all';
        }

        function getRoleOptionValue(role) {
            const normalized = String(role || '').trim().toLowerCase();
            if (normalized === 'exhibitors' || normalized === 'exhibitor') return 'exhibitors';
            if (normalized === 'speakers' || normalized === 'speaker') return 'speakers';
            if (normalized === 'investors' || normalized === 'investor' || normalized === 'pitch investors' || normalized === 'pitch investor') return 'investors';
            if (normalized === 'sponsors' || normalized === 'sponsor') return 'sponsors';
            if (normalized === 'partners' || normalized === 'partner') return 'partners';
            if (normalized === 'members' || normalized === 'member') return 'members';
            return 'all';
        }

        function getRoleDisplayLabel(role) {
            const normalized = String(role || '').trim().toLowerCase();
            if (normalized === 'exhibitors' || normalized === 'exhibitor') return 'Exhibitor';
            if (normalized === 'speakers' || normalized === 'speaker') return 'Speaker';
            if (normalized === 'investors' || normalized === 'investor' || normalized === 'pitch investors' || normalized === 'pitch investor') return 'Pitch Investor';
            if (normalized === 'sponsors' || normalized === 'sponsor') return 'Sponsor';
            if (normalized === 'partners' || normalized === 'partner') return 'Partner';
            if (normalized === 'members' || normalized === 'member') return 'Member';
            return 'All Leads';
        }

        function inferRoleFromQuery(query) {
            const text = String(query || '').toLowerCase();
            if (text.match(/\b(speakers|speaker)\b/)) return 'speakers';
            if (text.match(/\b(exhibitors|exhibitor)\b/)) return 'exhibitors';
            if (text.match(/\b(investors|investor|pitch investor|pitch investors)\b/)) return 'investors';
            if (text.match(/\b(sponsors|sponsor|partners|partner)\b/)) return 'sponsors';
            if (text.match(/\b(members|member)\b/)) return 'members';
            return 'all';
        }

        async function performAiSearch() {
            const queryInput = document.getElementById('aiSearchInput');
            const responseContainer = document.getElementById('aiSearchResponse');
            const roleSelect = document.getElementById('dashboardRoleFilter');
            const showSelect = document.getElementById('dashboardShowFilter');

            if (!queryInput || !responseContainer || !roleSelect || !showSelect) {
                return;
            }

            const query = queryInput.value.trim();
            if (!query) {
                responseContainer.classList.add('hidden');
                return;
            }

            // Reset retry counter for new queries
            responseContainer.dataset.aiRetryCount = '0';

            const inferredRole = inferRoleFromQuery(query);
            if (inferredRole !== 'all') {
                roleSelect.value = inferredRole;
            }

            const role = roleSelect.value || 'all';
            const show = showSelect.value || '';

            responseContainer.innerHTML = '<div class="ai-search-loading">Thinking... generating your response.</div>';
            responseContainer.classList.remove('hidden');

            try {
                const payload = new URLSearchParams();
                payload.append('action', 'ai_search');
                payload.append('query', query);
                payload.append('role', role);
                payload.append('show', show);

                const response = await fetch('staff-dashboard.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: payload.toString()
                });

                const rawText = await response.text();
                let json = null;
                try {
                    json = rawText ? JSON.parse(rawText) : null;
                } catch (parseError) {
                    throw new Error('Invalid server response: ' + rawText);
                }

                if (!response.ok || json?.status !== 'success') {
                    const message = json?.message || 'Unable to get an answer. Please try again.';
                    // Detect quota messages and handle with cooldown + retry
                    const msgLower = String(message || '').toLowerCase();
                    if (msgLower.includes('quota') || msgLower.includes('rate limit') || msgLower.includes('exceeded')) {
                        console.warn('[AI] Quota/rate limit detected:', message);
                        handleQuotaResponse(responseContainer, message);
                        return;
                    }
                    responseContainer.innerHTML = '<div class="ai-search-loading">Unable to get an answer. ' + message + '</div>';
                    return;
                }

                // Normalize response: accept arrays or strings and join lengthy parts
                let responseRaw = json.response;
                let responseText = '';
                if (Array.isArray(responseRaw)) {
                    responseText = responseRaw.join('\n\n');
                } else {
                    responseText = String(responseRaw || '').trim();
                }

                // Strip common assistant labels (e.g. "AI Assistant") that the model may prepend
                responseText = responseText.replace(/^\s*AI\s*Assistant[:\-\s]*/i, '').trim();

                responseContainer.innerHTML = '<div class="ai-response-body">' + responseText.replace(/</g, '&lt;') + '</div>';
            } catch (error) {
                console.error('AI search error:', error);
                const message = error?.message || '';
                const msgLower = String(message || '').toLowerCase();
                if (msgLower.includes('quota') || msgLower.includes('rate limit') || msgLower.includes('exceeded')) {
                    console.warn('[AI] Quota/rate limit in catch block:', message);
                    handleQuotaResponse(responseContainer, message);
                    return;
                }
                const display = message || 'Error connecting to AI service. Please try again.';
                responseContainer.innerHTML = '<div class="ai-search-loading">Error connecting to AI service. ' + display + '</div>';
            }
        }

        // Handle quota exceeded responses: show countdown and retry automatically (with limited retries)
        function handleQuotaResponse(responseContainer, message) {
            try {
                const maxRetries = 3;
                const current = parseInt(responseContainer.dataset.aiRetryCount || '0', 10) || 0;
                if (current >= maxRetries) {
                    responseContainer.innerHTML = "⏳ <strong>API quota exceeded.</strong> You've hit the free tier limit. Please wait a few minutes and try again, or check your billing settings at <a href='https://ai.google.dev' target='_blank'>Google AI Console</a>.";
                    return;
                }

                const retryIndex = current;
                
                // Try to extract recommended retry time from the error message
                let waitSeconds = null;
                const retryMatch = String(message || '').match(/retry in ([\d.]+)\s*s/i);
                if (retryMatch && retryMatch[1]) {
                    waitSeconds = Math.ceil(parseFloat(retryMatch[1]));
                }
                
                // Fallback to exponential backoff: 5, 10, 20
                if (!waitSeconds || waitSeconds < 3) {
                    waitSeconds = Math.min(5 * Math.pow(2, retryIndex), 25);
                }

                let remaining = waitSeconds;
                responseContainer.dataset.aiRetryCount = String(current + 1);

                const updateHtml = (s) => {
                    responseContainer.innerHTML = `⏳ <strong>API is rate-limiting...</strong> Retrying in <strong>${s}s</strong>...`;
                };

                updateHtml(remaining);
                const timerId = setInterval(() => {
                    remaining -= 1;
                    if (remaining <= 0) {
                        clearInterval(timerId);
                        // Trigger retry
                        performAiSearch();
                    } else {
                        updateHtml(remaining);
                    }
                }, 1000);
            } catch (e) {
                console.error('Quota handler failed', e);
                responseContainer.innerHTML = "⏳ <strong>API quota exceeded.</strong> Please wait a few moments and try again.";
            }
        }

        function startAiVoiceCapture() {
            const input = document.getElementById('aiSearchInput');
            const voiceButton = document.getElementById('aiVoiceSearchButton');
            const responseContainer = document.getElementById('aiSearchResponse');
            if (!input || !voiceButton) {
                return;
            }

            const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition || window.mozSpeechRecognition || window.msSpeechRecognition;
            if (!SpeechRecognition) {
                const message = 'Voice input is not supported in this browser. Please use Chrome or Edge with microphone access.';
                console.warn(message);
                if (responseContainer) {
                    responseContainer.classList.remove('hidden');
                    responseContainer.innerHTML = '<div class="ai-search-loading">' + message + '</div>';
                } else {
                    alert(message);
                }
                return;
            }

            const recognition = new SpeechRecognition();
            recognition.lang = 'en-US';
            recognition.interimResults = true;
            recognition.maxAlternatives = 1;
            recognition.continuous = false;

            recognition.onstart = () => {
                voiceButton.classList.add('speaking');
                if (responseContainer) {
                    responseContainer.classList.remove('hidden');
                    responseContainer.innerHTML = '<div class="ai-search-loading">Listening... speak now.</div>';
                }
            };

            recognition.onresult = (event) => {
                const transcript = Array.from(event.results)
                    .map(result => result[0].transcript)
                    .join(' ');
                input.value = transcript;
                input.focus();
                adjustAiSearchInputHeight();
            };

            recognition.onspeechend = () => {
                recognition.stop();
            };

            recognition.onend = () => {
                voiceButton.classList.remove('speaking');
            };

            recognition.onerror = (event) => {
                voiceButton.classList.remove('speaking');
                const errorMessage = event.error ? event.error.replace(/_/g, ' ') : 'Voice recognition failed.';
                const message = 'Voice recognition failed: ' + errorMessage + '. Please try again or type your query.';
                console.error(message, event);
                if (responseContainer) {
                    responseContainer.classList.remove('hidden');
                    responseContainer.innerHTML = '<div class="ai-search-loading">' + message + '</div>';
                } else {
                    alert(message);
                }
            };

            try {
                recognition.start();
            } catch (error) {
                voiceButton.classList.remove('speaking');
                console.error('Voice recognition failed to start:', error);
                const message = 'Voice recognition failed to start. Please check microphone permissions and try again.';
                if (responseContainer) {
                    responseContainer.classList.remove('hidden');
                    responseContainer.innerHTML = '<div class="ai-search-loading">' + message + '</div>';
                } else {
                    alert(message);
                }
            }
        }

        function adjustAiSearchInputHeight() {
            const textarea = document.getElementById('aiSearchInput');
            if (!textarea) return;
            textarea.style.height = 'auto';
            const nextHeight = Math.min(textarea.scrollHeight, 180);
            textarea.style.height = `${nextHeight}px`;
        }

        function initAiSearch() {
            const queryInput = document.getElementById('aiSearchInput');
            const voiceButton = document.getElementById('aiVoiceSearchButton');
            const responseContainer = document.getElementById('aiSearchResponse');

            if (queryInput) {
                adjustAiSearchInputHeight();
                queryInput.addEventListener('input', adjustAiSearchInputHeight);
                queryInput.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' && !event.shiftKey && !event.ctrlKey && !event.metaKey && !event.altKey) {
                        event.preventDefault();
                        performAiSearch();
                    }
                });
            }

            if (voiceButton) {
                voiceButton.addEventListener('click', startAiVoiceCapture);
            }

            // Close response bubble and registration previews when clicking outside
            document.addEventListener('click', (event) => {
                const target = event.target && event.target.nodeType === Node.TEXT_NODE ? event.target.parentNode : event.target;
                const isClickInsideResponse = responseContainer && target && responseContainer.contains(target);
                const isClickOnInput = queryInput && target && queryInput.contains(target);
                const isClickOnButton = voiceButton && target && voiceButton.contains(target);
                const isClickInsideLeadBubble = target && target.closest('.lead-form-bubble');
                const isClickOnLeadTrigger = target && target.closest('.lead-form-trigger');

                if (!isClickInsideResponse && !isClickOnInput && !isClickOnButton) {
                    responseContainer && responseContainer.classList.add('hidden');
                }

                if (!isClickInsideLeadBubble && !isClickOnLeadTrigger) {
                    closeAllLeadFormBubbles();
                }
            });
        }

        window.addEventListener('DOMContentLoaded', initAiSearch);

        async function updateDashboardByRole() {
            const roleSelect = document.getElementById('dashboardRoleFilter');
            const showSelect = document.getElementById('dashboardShowFilter');
            currentRole = normalizeRoleValue(roleSelect.value);
            currentShow = showSelect.value || '';
            currentPage = 1;
            await loadDashboardData();
        }

        async function loadDashboardData() {
            // Load metrics, charts, show cards, and table independently so one failure does not block the rest.
            try {
                const metricsData = await fetchDashboardMetrics(currentRole, currentShow);
                updateMetricsDisplay(metricsData);
            } catch (error) {
                console.error('Error loading metrics:', error);
            }

            try {
                const showMetrics = await fetchShowCarouselData(currentRole);
                renderShowCarousel(showMetrics);
            } catch (error) {
                console.error('Error loading show carousel:', error);
            }

            try {
                await loadActiveTabCharts();
            } catch (error) {
                console.error('Error loading tab charts:', error);
            }

            try {
                await loadLeadsTable(currentRole, currentPage, '', '', currentShow);
            } catch (error) {
                console.error('Error loading leads table:', error);
                showNotification('Error loading leads table', 'error');
            }
        }

        async function fetchDashboardMetrics(role, show = '') {
            const form = new FormData();
            form.append('action', 'fetch_metrics');
            form.append('role', role);
            form.append('show', show);
            appendFilterValuesToForm(form);
            
            const response = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });
            
            const data = await response.json();
            return data.status === 'success' ? data.data : {};
        }

        async function fetchFunnelData(role, show = '') {
            const form = new FormData();
            form.append('action', 'fetch_funnel');
            form.append('role', role);
            form.append('show', show);
            appendFilterValuesToForm(form);
            
            const response = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });
            
            const data = await response.json();
            return data.status === 'success' ? data.data : {};
        }

        async function fetchSourcesData(role, show = '') {
            const form = new FormData();
            form.append('action', 'fetch_sources');
            form.append('role', role);
            form.append('show', show);
            appendFilterValuesToForm(form);
            
            const response = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });
            
            const data = await response.json();
            return data.status === 'success' ? data.data : [];
        }

        async function fetchRevenueSourcesData(role, show = '', groupBy = 'payment_method') {
            const form = new FormData();
            form.append('action', 'fetch_revenue_sources');
            form.append('role', role);
            form.append('show', show);
            form.append('group_by', groupBy);
            appendFilterValuesToForm(form);

            const response = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });
            const data = await response.json();
            return data.status === 'success' ? data.data : [];
        }

        async function fetchStatusDistributionData(role, show = '') {
            const form = new FormData();
            form.append('action', 'fetch_status_distribution');
            form.append('role', role);
            form.append('show', show);
            appendFilterValuesToForm(form);

            const response = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });
            const data = await response.json();
            return data.status === 'success' ? data.data : [];
        }

        async function fetchShowCarouselData(role) {
            const form = new FormData();
            form.append('action', 'fetch_show_metrics');
            form.append('role', role);

            const response = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });

            const data = await response.json();
            return data.status === 'success' ? data.data : {};
        }

        function getShowMetaByName(showName) {
            const normalized = String(showName || '').trim().toLowerCase();
            for (const key in showCarouselMeta) {
                if (normalized.includes(key)) {
                    return showCarouselMeta[key];
                }
            }
            return { id: showName.toLowerCase(), name: showName, display: showName, date: 'TBD', venue: '', link: '' };
        }

        function getCarouselShowNames() {
            const showSelect = document.getElementById('dashboardShowFilter');
            if (showSelect) {
                const names = Array.from(showSelect.options)
                    .map(option => String(option.value || '').trim())
                    .filter(value => value !== '');
                if (names.length) {
                    return names;
                }
            }

            return Object.keys(showCarouselMeta || {});
        }

        function getUpcomingShowKey() {
            const today = new Date();
            let nextKey = null;
            let smallestDiff = Infinity;
            Object.values(showCarouselMeta).forEach(meta => {
                if (!meta.start_date) return;
                const eventDate = new Date(`${meta.start_date}T00:00:00`);
                const diff = eventDate - today;
                if (diff >= 0 && diff < smallestDiff) {
                    smallestDiff = diff;
                    nextKey = meta.id;
                }
            });
            return nextKey || Object.values(showCarouselMeta)[0]?.id || '';
        }

        function formatCountdown(ms) {
            if (ms <= 0) return 'Live';
            const totalSeconds = Math.floor(ms / 1000);
            const days = Math.floor(totalSeconds / 86400);
            const hours = Math.floor((totalSeconds % 86400) / 3600);
            const minutes = Math.floor((totalSeconds % 3600) / 60);
            const seconds = totalSeconds % 60;
            const pad = value => String(value).padStart(2, '0');
            if (days > 0) {
                return `${days}d ${pad(hours)}:${pad(minutes)}:${pad(seconds)}`;
            }
            return `${pad(hours)}:${pad(minutes)}:${pad(seconds)}`;
        }

        function refreshShowCountdowns() {
            const now = new Date();
            const upcomingKey = getUpcomingShowKey();
            const countdownEls = document.querySelectorAll('.show-card-countdown');
            countdownEls.forEach(el => {
                const key = el.dataset.showKey;
                const meta = showCarouselMeta[key];
                const labelEl = el.querySelector('.show-card-countdown-label');
                const handEl = el.querySelector('.show-card-second-hand');
                if (!meta || !meta.start_date) {
                    if (labelEl) labelEl.textContent = '';
                    return;
                }
                const eventDate = new Date(`${meta.start_date}T00:00:00`);
                const diff = eventDate - now;
                if (key === upcomingKey) {
                    const text = diff <= 0 ? 'Live' : formatCountdown(diff);
                    if (labelEl) labelEl.textContent = text;
                } else {
                    if (labelEl) labelEl.textContent = '';
                }
            });
            document.querySelectorAll('.show-card').forEach(card => {
                card.classList.toggle('upcoming', card.dataset.showKey === upcomingKey);
            });
        }

        setInterval(refreshShowCountdowns, 1000);

        function selectShowFilter(showName) {
            const showSelect = document.getElementById('dashboardShowFilter');
            if (!showSelect) return;

            const normalizedName = String(showName || '').trim().toLowerCase();
            let matchedOption = Array.from(showSelect.options).find(option => {
                const value = String(option.value || '').trim().toLowerCase();
                const text = String(option.text || '').trim().toLowerCase();
                return value === normalizedName || text === normalizedName;
            });

            if (matchedOption) {
                showSelect.value = matchedOption.value;
            } else {
                const tempOption = document.createElement('option');
                tempOption.value = showName;
                tempOption.text = showName;
                tempOption.hidden = true;
                tempOption.selected = true;
                showSelect.appendChild(tempOption);
                showSelect.value = showName;
            }

            updateDashboardByRole();
        }

        function renderShowCarousel(showMetrics = {}) {
            const carousel = document.getElementById('showCarousel');
            if (!carousel) return;
            const showNames = getCarouselShowNames();
            const selectedShow = document.getElementById('dashboardShowFilter')?.value || '';
            const upcomingKey = getUpcomingShowKey();
            carousel.innerHTML = '';

            showNames.forEach(showName => {
                const meta = getShowMetaByName(showName);
                const metrics = showMetrics[showName] || { contact_initiated: 0, happy_to_proceed: 0, confirmed: 0 };
                const isSelected = selectedShow === showName;
                const key = meta.id || showName.toLowerCase();
                const titleColor = showTitleColors[key] || '#111827';
                const isUpcoming = key === upcomingKey;
                const button = document.createElement('button');
                button.type = 'button';
                let cls = 'show-card';
                if (isUpcoming) cls += ' upcoming';
                if (isSelected) cls += ' selected';
                button.className = cls;
                button.dataset.showName = showName;
                button.dataset.showKey = key;
                button.onclick = () => selectShowFilter(showName);
                button.style.setProperty('--show-title-color', titleColor);
                button.innerHTML = `
                    <span class="show-wave" aria-hidden="true"></span>
                    <div class="show-card-header">
                        <a href="${escapeHtml(meta.link)}" class="show-card-title-link" target="_blank" rel="noopener noreferrer" onclick="event.stopPropagation();">${escapeHtml(meta.name).toUpperCase()}</a>
                        <div class="show-card-date-row">
                            <span class="show-card-date">${escapeHtml(meta.date)}</span>
                            <span class="show-card-countdown" data-show-key="${escapeHtml(key)}">
                                <span class="show-card-countdown-label"></span>
                            </span>
                        </div>
                    </div>
                    <div class="show-metrics">
                        <div class="show-metric show-metric-confirmed"><span class="show-metric-value">${metrics.confirmed || 0}</span></div>
                        <div class="show-metric show-metric-happy"><span class="show-metric-value">${metrics.happy_to_proceed || 0}</span></div>
                        <div class="show-metric show-metric-contact"><span class="show-metric-value">${metrics.contact_initiated || 0}</span></div>
                    </div>
                `;
                carousel.appendChild(button);
                // Apply title color and animations
                try {
                    const anchor = button.querySelector('.show-card-title-link');
                    if (anchor) anchor.style.color = titleColor;
                    // Kick off wave sheen animation on newly created spans
                    const wave = button.querySelector('.show-wave');
                    if (wave) {
                        wave.style.animation = 'valueSheen 8.2s cubic-bezier(.3,.0,.2,1) infinite';
                        wave.style.webkitAnimation = wave.style.animation;
                        void wave.offsetWidth;
                    }
                    // Animate metric numbers inside the card
                    const confirmedEl = button.querySelector('.show-metric-confirmed .show-metric-value');
                    const happyEl = button.querySelector('.show-metric-happy .show-metric-value');
                    const contactEl = button.querySelector('.show-metric-contact .show-metric-value');
                    animateCount(confirmedEl, 0, parseInt(metrics.confirmed || 0), 900);
                    animateCount(happyEl, 0, parseInt(metrics.happy_to_proceed || 0), 900);
                    animateCount(contactEl, 0, parseInt(metrics.contact_initiated || 0), 900);
                } catch (e) {
                    // ignore animation errors
                }
            });
            refreshShowCountdowns();
        }

        function escapeHtml(value) {
            return String(value || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        // Count-up helpers
        function animateCount(el, start, end, duration = 800, formatter = v => String(v), decimals = 0) {
            if (!el) return;
            const startTime = performance.now();
            const isFloat = decimals > 0 || String(end).includes('.');
            const step = (now) => {
                const t = Math.min(1, (now - startTime) / duration);
                const value = start + (end - start) * (t);
                const display = isFloat ? value.toFixed(decimals) : Math.round(value);
                el.textContent = formatter(display);
                if (t < 1) requestAnimationFrame(step);
            };
            requestAnimationFrame(step);
        }

        function animateCurrency(el, start, end, duration = 1000) {
            if (!el) return;
            const startTime = performance.now();
            const step = (now) => {
                const t = Math.min(1, (now - startTime) / duration);
                const value = Math.round(start + (end - start) * t);
                el.textContent = '£' + value.toLocaleString('en-GB');
                if (t < 1) requestAnimationFrame(step);
            };
            requestAnimationFrame(step);
        }

        // Animate any existing show carousel numbers rendered server-side
        function animateExistingShowCardNumbers() {
            try {
                document.querySelectorAll('.show-metric-value').forEach(el => {
                    const raw = String(el.textContent || '').replace(/[^0-9.-]/g, '');
                    const target = parseInt(raw, 10) || 0;
                    animateCount(el, 0, target, 900);
                });
            } catch (e) {
                // ignore
            }
        }

        window.addEventListener('DOMContentLoaded', () => {
            animateExistingShowCardNumbers();
        });

        // Apply diagonal sheen animation and force reflow to ensure it starts (Safari-friendly)
        window.addEventListener('load', () => {
            try {
                document.querySelectorAll('.metric-wave').forEach((el) => {
                    const delay = window.getComputedStyle(el).animationDelay || '0s';
                    el.style.animation = `metricSweep 3.2s ease-in-out infinite ${delay}`;
                    el.style.webkitAnimation = el.style.animation;
                    void el.offsetWidth;
                });
                document.querySelectorAll('.show-wave').forEach((el) => {
                    el.style.animation = 'valueSheen 8.2s cubic-bezier(.3,.0,.2,1) infinite';
                    el.style.webkitAnimation = el.style.animation;
                    void el.offsetWidth;
                });
            } catch (e) {
                console.warn('wave init failed', e);
            }
        });

        function updateMetricsDisplay(metrics) {
            // Smooth count-up animations
            const incomingEl = document.getElementById('metric-total-incoming');
            const revenueEl = document.getElementById('metric-total-revenue');
            const conversionEl = document.getElementById('metric-conversion-rate');
            const confirmedEl = document.getElementById('metric-confirmed');

            animateCount(incomingEl, 0, parseInt(metrics.total_incoming || 0), 900);
            if (userCanSeeRevenue && revenueEl) {
                animateCurrency(revenueEl, 0, parseFloat(metrics.total_revenue || 0), 1100);
            }
            animateCount(conversionEl, 0, parseFloat(metrics.conversion_rate || 0), 900, val => `${val}%`, 1);
            animateCount(confirmedEl, 0, parseInt(metrics.confirmed_bookings || 0), 900);
        }

        function updateFunnelChart(data) {
            if (typeof Chart === 'undefined') {
                console.warn('Chart.js is not available; funnel chart will not render.');
                return;
            }

            const ctx = document.getElementById('funnelChart');
            if (!ctx) return;
            
            const labels = Object.keys(data);
            const values = Object.values(data);
            
            const funnelColors = {
                'Fresh':                  '#7c3aed',
                'Followup Initiated':     '#d1d5db',
                'Discussion in Progress': '#fbbf24',
                'Quotation Sent':         '#86efac',
                'Deal Confirmed':         '#15803d',
                'Not Interested':         '#ef4444',
                'Duplicate Entry':        '#9ca3af',
            };
            const barColors = labels.map(l => funnelColors[l] || '#7c3aed');

            // Wrap labels longer than 10 chars into two lines
            const wrappedLabels = labels.map(l => {
                const words = l.split(' ');
                if (words.length <= 1 || l.length <= 10) return l;
                const mid = Math.ceil(words.length / 2);
                return [words.slice(0, mid).join(' '), words.slice(mid).join(' ')];
            });

            if (funnelChartInstance) {
                funnelChartInstance.data.labels = wrappedLabels;
                funnelChartInstance.data.datasets[0].data = values;
                funnelChartInstance.data.datasets[0].backgroundColor = barColors;
                funnelChartInstance.update('none');
                return;
            }

            funnelChartInstance = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: wrappedLabels,
                    datasets: [{
                        label: 'Lead Count',
                        data: values,
                        backgroundColor: barColors,
                        borderRadius: 8,
                        borderWidth: 0,
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            mode: 'index',
                            intersect: false,
                            callbacks: {
                                title: ctx => labels[ctx[0].dataIndex],
                            }
                        }
                    },
                    scales: {
                        x: {
                            grid: { display: false },
                            ticks: { font: { size: 11 } }
                        },
                        y: { beginAtZero: true, ticks: { precision: 0 } }
                    }
                }
            });
        }

        function updateSourcesChart(data) {
            if (typeof Chart === 'undefined') {
                console.warn('Chart.js is not available; sources chart will not render.');
                return;
            }

            const ctx = document.getElementById('sourcesChart');
            if (!ctx) return;
            
            const labels = data.map(item => item.source);
            const values = data.map(item => parseInt(item.total));
            
            if (sourcesChartInstance) {
                sourcesChartInstance.data.labels = labels;
                sourcesChartInstance.data.datasets[0].data = values;
                sourcesChartInstance.update('none');
                return;
            }

            sourcesChartInstance = new Chart(ctx, {
                type: 'doughnut',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Lead Sources',
                        data: values,
                        backgroundColor: ['#0d6efd', '#198754', '#fd7e14', '#6f42c1', '#0dcaf0', '#dc3545', '#20c997', '#ffc107'],
                        hoverOffset: 10,
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom' },
                        tooltip: { 
                            callbacks: { 
                                label: function(context) { 
                                    return context.label + ': ' + context.parsed; 
                                } 
                            } 
                        }
                    }
                }
            });
        }

        function updateRevenueSourcesChart(data) {
            if (typeof Chart === 'undefined') {
                console.warn('Chart.js is not available; revenue sources chart will not render.');
                return;
            }

            const ctx = document.getElementById('revenueSourcesChart');
            if (!ctx) return;

            const labels = data.map(item => item.source);
            const values = data.map(item => parseFloat(item.revenue));
            const colors = ['#0d6efd', '#0dcaf0', '#fd7e14', '#6f42c1', '#20c997', '#dc3545', '#8b5cf6', '#f59e0b'];

            if (revenueSourcesChartInstance) {
                revenueSourcesChartInstance.data.labels = labels;
                revenueSourcesChartInstance.data.datasets[0].data = values;
                revenueSourcesChartInstance.data.datasets[0].backgroundColor = colors.slice(0, labels.length);
                revenueSourcesChartInstance.update('none');
                return;
            }

            revenueSourcesChartInstance = new Chart(ctx, {
                type: 'pie',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Revenue',
                        data: values,
                        backgroundColor: colors.slice(0, labels.length),
                        hoverOffset: 12,
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom' },
                        tooltip: {
                            enabled: userCanSeeRevenue,
                            callbacks: {
                                label: function(context) {
                                    return `${context.label}: £${context.parsed.toLocaleString('en-GB')}`;
                                }
                            }
                        }
                    }
                }
            });
        }

        function updateStatusDonutChart(data) {
            if (typeof Chart === 'undefined') {
                console.warn('Chart.js is not available; status donut chart will not render.');
                return;
            }

            const ctx = document.getElementById('statusDonutChart');
            if (!ctx) return;

            const selectedStatus = getSelectedStatusForChart();
            const labels = data.map(item => item.status);
            const values = data.map(item => parseInt(item.total, 10));
            const colors = data.map(item => item.color || '#64748b');
            const offsets = data.map(item => normalizeLeadStatus(String(item.status || '')) === selectedStatus ? 14 : 0);
            const borderColors = data.map(item => normalizeLeadStatus(String(item.status || '')) === selectedStatus ? '#1f2937' : '#ffffff');
            const borderWidths = data.map(item => normalizeLeadStatus(String(item.status || '')) === selectedStatus ? 4 : 1);

            if (statusDonutChartInstance) {
                statusDonutChartInstance.data.labels = labels;
                statusDonutChartInstance.data.datasets[0].data = values;
                statusDonutChartInstance.data.datasets[0].backgroundColor = colors;
                statusDonutChartInstance.data.datasets[0].offset = offsets;
                statusDonutChartInstance.data.datasets[0].borderColor = borderColors;
                statusDonutChartInstance.data.datasets[0].borderWidth = borderWidths;
                statusDonutChartInstance.update('none');
                return;
            }

            statusDonutChartInstance = new Chart(ctx, {
                type: 'doughnut',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Status Distribution',
                        data: values,
                        backgroundColor: colors,
                        hoverOffset: 10,
                        offset: offsets,
                        borderColor: borderColors,
                        borderWidth: borderWidths
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '60%',
                    plugins: {
                        legend: { position: 'bottom' },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    return `${context.label}: ${context.parsed}`;
                                }
                            }
                        }
                    }
                }
            });
        }

                async function loadActiveTabCharts() {
            updateStatusFilterPillLabel();
            const activeTab = document.querySelector('.dashboard-tab.active')?.dataset.tab || 'performance';
            if (activeTab === 'performance') {
                const [revenueData, statusData] = await Promise.all([
                    fetchRevenueSourcesData(currentRole, currentShow, 'payment_method'),
                    fetchStatusDistributionData(currentRole, currentShow)
                ]);
                updateRevenueSourcesChart(revenueData);
                updateStatusDonutChart(statusData);
            } else if (activeTab === 'activity') {
                const [bottleneckData, activityData] = await Promise.all([
                    fetchActivityBottleneckData(currentRole, currentShow),
                    fetchActivityOutcomeData(currentRole, currentShow)
                ]);
                updateBottleneckChart(bottleneckData);
                updateActivityOutcomeChart(activityData);
            } else {
                const [funnelData, sourcesData] = await Promise.all([
                    fetchFunnelData(currentRole, currentShow),
                    fetchSourcesData(currentRole, currentShow)
                ]);
                updateFunnelChart(funnelData);
                updateSourcesChart(sourcesData);
            }
        }

        function initDashboardTabs() {
            document.querySelectorAll('.dashboard-tab').forEach(tab => {
                tab.addEventListener('click', () => {
                    if (tab.classList.contains('active')) return;
                    document.querySelectorAll('.dashboard-tab').forEach(btn => {
                        btn.classList.remove('active');
                        btn.setAttribute('aria-selected', 'false');
                    });
                    document.querySelectorAll('.dashboard-tab-panel').forEach(panel => {
                        panel.classList.remove('active');
                        panel.setAttribute('aria-hidden', 'true');
                    });
                    tab.classList.add('active');
                    tab.setAttribute('aria-selected', 'true');
                    const panel = document.getElementById(`tab-${tab.dataset.tab}`);
                    if (panel) {
                        panel.classList.add('active');
                        panel.setAttribute('aria-hidden', 'false');
                    }
                    loadActiveTabCharts();
                });
            });
        }

        async function fetchActivityBottleneckData(role, show = '') {
            const form = new FormData();
            form.append('action', 'fetch_activity_bottleneck');
            form.append('role', role);
            form.append('show', show);
            appendFilterValuesToForm(form);

            const response = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });
            const data = await response.json();
            return data.status === 'success' ? data.data : [];
        }

        async function fetchActivityOutcomeData(role, show = '') {
            const form = new FormData();
            form.append('action', 'fetch_activity_outcome');
            form.append('role', role);
            form.append('show', show);
            appendFilterValuesToForm(form);

            const response = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });
            const data = await response.json();
            return data.status === 'success' ? data.data : [];
        }

        function updateBottleneckChart(data) {
            if (typeof Chart === 'undefined') {
                console.warn('Chart.js is not available; bottleneck chart will not render.');
                return;
            }

            const ctx = document.getElementById('bottleneckChart');
            if (!ctx) return;

            const labels = data.map(item => item.rep);
            const contactData = data.map(item => parseInt(item.contact_initiated));
            const happyData = data.map(item => parseInt(item.happy_to_proceed));

            if (bottleneckChartInstance) {
                bottleneckChartInstance.data.labels = labels;
                bottleneckChartInstance.data.datasets[0].data = contactData;
                bottleneckChartInstance.data.datasets[1].data = happyData;
                bottleneckChartInstance.update('none');
                return;
            }

            bottleneckChartInstance = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [
                        {
                            label: 'Discussion in Progress',
                            data: contactData,
                            backgroundColor: '#f59e0b',
                            borderRadius: 8,
                        },
                        {
                            label: 'Quotation Sent',
                            data: happyData,
                            backgroundColor: '#d9ead3',
                            borderRadius: 8,
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom' },
                        tooltip: { mode: 'index', intersect: false }
                    },
                    scales: {
                        x: { stacked: false, grid: { display: false } },
                        y: { beginAtZero: true, ticks: { precision: 0 } }
                    }
                }
            });
        }

        function updateActivityOutcomeChart(data) {
            if (typeof Chart === 'undefined') {
                console.warn('Chart.js is not available; activity outcome chart will not render.');
                return;
            }

            const ctx = document.getElementById('activityOutcomeChart');
            if (!ctx) return;

            const labels = data.map(item => item.rep);
            const callData = data.map(item => parseInt(item.call_count));
            const emailData = data.map(item => parseInt(item.email_count));
            const whatsappData = data.map(item => parseInt(item.whatsapp_count));
            const confirmedData = data.map(item => parseInt(item.confirmed));

            if (activityOutcomeChartInstance) {
                activityOutcomeChartInstance.data.labels = labels;
                activityOutcomeChartInstance.data.datasets[0].data = callData;
                activityOutcomeChartInstance.data.datasets[1].data = emailData;
                activityOutcomeChartInstance.data.datasets[2].data = whatsappData;
                activityOutcomeChartInstance.data.datasets[3].data = confirmedData;
                activityOutcomeChartInstance.update('none');
                return;
            }

            activityOutcomeChartInstance = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [
                        { label: 'Call Count', data: callData, backgroundColor: '#0d6efd', borderRadius: 8 },
                        { label: 'Email Count', data: emailData, backgroundColor: '#6f42c1', borderRadius: 8 },
                        { label: 'Whatsapp Count', data: whatsappData, backgroundColor: '#20c997', borderRadius: 8 },
                        {
                            type: 'line',
                            label: 'Deal Confirmed Leads',
                            data: confirmedData,
                            borderColor: '#166534',
                            backgroundColor: 'rgba(22,101,52,0.08)',
                            borderWidth: 3,
                            borderDash: [6, 4],
                            tension: 0.35,
                            fill: false,
                            pointRadius: 4,
                            pointBackgroundColor: '#166534',
                            pointBorderColor: '#d9f99d',
                            yAxisID: 'y1',
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom' },
                        tooltip: { mode: 'index', intersect: false }
                    },
                    scales: {
                        x: { stacked: false, grid: { display: false } },
                        y: { beginAtZero: true, ticks: { precision: 0 }, title: { display: true, text: 'Activity Count' } },
                        y1: { position: 'right', beginAtZero: true, ticks: { precision: 0 }, grid: { drawOnChartArea: false }, title: { display: true, text: 'Confirmed Deals' } }
                    }
                }
            });
        }

        async function loadLeadsTable(role, page, search = '', status = '', show = '') {
            try {
                const searchValue = search || document.getElementById('searchInput').value;
                const statusValue = status || document.getElementById('statusFilter').value;
                const form = new FormData();
                form.append('action', 'fetch_leads_filtered');
                form.append('role', role);
                form.append('search', searchValue);
                form.append('followup_start', document.getElementById('followupStartDate').value);
                form.append('followup_end', document.getElementById('followupEndDate').value);
                form.append('page', page);
                form.append('per_page', leadsPerPage);
                form.append('show', show);
                if (statusValue) {
                    form.append('status', statusValue);
                }
                appendFilterValuesToForm(form);

                const response = await fetch('staff-dashboard.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'include',
                    body: form
                });

                const responseText = await response.text();
                let data;
                try {
                    data = JSON.parse(responseText);
                } catch (parseError) {
                    console.error('Invalid JSON response from fetch_leads_filtered:', responseText);
                    const tbody = document.getElementById('leadsTableBody');
                    tbody.innerHTML = '<tr><td colspan="24" style="text-align:center;padding:40px;color:#b91c1c;">Invalid server response. Check browser console for details.</td></tr>';
                    return;
                }

                if (data.status === 'success') {
                    populateLeadsTable(data.leads, role);
                    updatePagination(page, data.total_pages, data.total_count);
                } else {
                    console.error('Error loading leads:', data);
                    const tbody = document.getElementById('leadsTableBody');
                    tbody.innerHTML = '<tr><td colspan="24" style="text-align:center;padding:40px;color:#b91c1c;">Unable to load leads: ' + (data.message || 'Unexpected server response') + '</td></tr>';
                }
            } catch (error) {
                console.error('Error loading leads:', error);
                const tbody = document.getElementById('leadsTableBody');
                tbody.innerHTML = '<tr><td colspan="24" style="text-align:center;padding:40px;color:#b91c1c;">Unable to load leads due to a network or parsing error.</td></tr>';
            }
        }

        function getDisplayName(lead) {
            if (!lead || typeof lead !== 'object') return '-';
            return lead.name
                || lead.lead_name
                || lead.full_name
                || (lead.first_name || lead.last_name ? `${lead.first_name || ''} ${lead.last_name || ''}`.trim() : '')
                || lead.exhibitor_full_name
                || lead.speaker_full_name
                || lead.investor_full_name
                || lead.partner_full_name
                || lead.sponsor_full_name
                || lead.member_full_name
                || lead.email
                || lead.company_name
                || '-';
        }

        function populateLeadsTable(leads, role) {
            const tbody = document.getElementById('leadsTableBody');
            tbody.innerHTML = '';
            
            if (leads.length === 0) {
                tbody.innerHTML = '<tr><td colspan="24" style="text-align: center; padding: 40px; color: #999;">No leads found</td></tr>';
                return;
            }
            
            // Update dynamic column headers based on role
            updateDynamicColumns(role);
            
            leads.forEach(lead => {
                const personName = getDisplayName(lead);
                const replyStatus = (lead.reply_status || lead.status || 'fresh');
                const emailCount = (lead.email_count ?? 0);
                const callCount = (lead.call_count ?? 0);
                const whatsappCount = (lead.whatsapp_count ?? 0);
                const companyWebsiteValue = lead.company_website || lead.website_update || '';
                const personalLinkedIn = lead.personal_linkedin || lead.linkedin || '';
                const amountValue = (lead.amount ?? lead.amount_incl_vat ?? '');
                const sumupLinkValue = lead.sumup_custom_link || lead.sumup_link || '';
                const tr = document.createElement('tr');
                const statusValue = String(lead.reply_status || '').trim().toLowerCase();
                tr.dataset.status = statusValue || 'unknown';
                tr.dataset.email = lead.email || '';
                if (lead.lead_id) tr.dataset.leadId = lead.lead_id;
                
                // Escape HTML
                const escape = (str) => {
                    const div = document.createElement('div');
                    div.textContent = str || '';
                    return div.innerHTML;
                };

                const assignedOptions = getAssignedToOptions();
                const assignedValue = lead.assigned_to || 'Unassigned';
                const assignedSelect = `
                    <div class="assigned-to-select-wrap">
                        <select data-field="assigned_to" class="assigned-to-dropdown">
                            ${assignedOptions.map(option => `<option value="${escape(option)}"${option === assignedValue ? ' selected' : ''}>${escape(option)}</option>`).join('')}
                        </select>
                        <button type="button" class="assigned-to-edit-btn" title="Manage assignees">✎</button>
                    </div>
                `;
                tr.innerHTML = `
                    <td class="assigned-to-cell">${assignedSelect}</td>
                    <td class="date-picker-cell"><span class="date-display-text">${formatDateDisplay(lead.lead_date)}</span><input type="date" data-field="lead_date" value="${(lead.lead_date||'').substring(0,10)}"></td>
                    <td contenteditable="true" data-field="lead_source">${escape(lead.lead_source || '-')}</td>
                    <td class="lead-name-cell">
                        <span contenteditable="true" data-field="name">${escape(personName)}</span>
                        <button type="button" class="lead-profile-button" data-email="${escape(lead.email || '')}" title="Open registration details">ⓘ</button>
                        <button type="button" class="lead-msg-button" title="Open in Messenger"
                            data-email="${escape(lead.email||'')}" data-name="${escape(personName)}"
                            data-company="${escape(lead.company_name||'')}" data-mobile="${escape(lead.mobile||'')}">💬</button>
                    </td>
                    <td contenteditable="true" data-field="company_name">${escape(lead.company_name || '-')}</td>
                    <td contenteditable="true" data-field="mobile">${escape(lead.mobile || '-')}</td>
                    <td contenteditable="true" data-field="designation">${escape(lead.designation || '-')}</td>
                    <td contenteditable="true" data-field="email">${escape(lead.email || '')}</td>
                    <td contenteditable="true" data-field="interested_in">${escape(lead.interested_in || '-')}</td>
                    <td contenteditable="true" data-field="show_name">${escape(lead.show_name || '-')}</td>
                    <td class="date-picker-cell"><span class="date-display-text">${formatDateDisplay(lead.next_followup)}</span><input type="date" data-field="next_followup" value="${(lead.next_followup||'').substring(0,10)}"></td>
                    <td>
                        <select data-field="reply_status" class="status-dropdown">
                            ${renderStatusOptions(replyStatus.toLowerCase())}
                        </select>
                    </td>
                    <td class="comment-cell">
                        <button type="button"
                                class="comment-cell-action"
                                data-email="${escapeAttribute(lead.email || '')}"
                                data-comment="${escapeAttribute(lead.comments || '')}"
                                title="${escapeAttribute(lead.comments || 'No comments')}">
                            ${escape(lead.comments ? truncateCommentText(lead.comments, 40) : 'No comments')}
                        </button>
                    </td>
                    <td contenteditable="true" data-field="email_count">${escape(emailCount)}</td>
                    <td contenteditable="true" data-field="call_count">${escape(callCount)}</td>
                    <td contenteditable="true" data-field="whatsapp_count">${escape(whatsappCount)}</td>
                    <td contenteditable="true" data-field="company_website">${escape(companyWebsiteValue || '-')}</td>
                    <td contenteditable="true" data-field="personal_linkedin">${escape(personalLinkedIn || '-')}</td>
                    <td contenteditable="true" data-field="stand_size">${escape(lead.stand_size || '-')}</td>
                    <td contenteditable="true" data-field="payment_method">${escape(lead.payment_method || '-')}</td>
                    <td contenteditable="true" data-field="amount">${escape(amountValue || '-')}</td>
                    <td contenteditable="true" data-field="payment_status">${escape(lead.payment_status || '-')}</td>
                    <td>
                        <div class="sumup-input-container">
                            <input type="text"
                                   class="sumup-input"
                                   id="sumup_${escape(lead.email || '')}"
                                   placeholder="Paste SumUp link..."
                                   value="${escape(sumupLinkValue || '')}"
                                   title="Paste custom SumUp discount link here"
                                   onblur="saveSumUpLink('${escape(lead.email || '')}', this)">
                        </div>
                    </td>
                `;
                
                // apply color styling based on reply_status/comments
                try {
                    const colorInfo = getRowColorFromLead(lead);
                    if (colorInfo && colorInfo.bg) {
                        tr.style.backgroundColor = colorInfo.bg;
                        tr.style.color = colorInfo.text || '';
                        tr.dataset.color = colorInfo.color_class || '';
                    }
                } catch (e) {
                    // ignore
                }
                // event delegation on the table body handles lead info clicks
                // leave the button markup clean and avoid duplicate bindings
                tbody.appendChild(tr);
            });
        }

        function getRowColorFromLead(lead) {
            const comments = String(lead.comments || '').toLowerCase();
            const meetingBooked = parseInt(lead.meeting_booked || 0, 10);
            const replyStatus = normalizeLeadStatus(String(lead.reply_status || ''));

            switch (replyStatus) {
                case 'fresh':
                    return { bg: '#ffffff', text: '#000' };
                case 'followup initiated':
                    return { bg: '#ffffff', text: '#000' };
                case 'discussion in progress':
                    return { bg: '#fff2cc', text: '#000' };
                case 'quotation sent':
                    return { bg: '#d9ead3', text: '#000' };
                case 'deal confirmed':
                    return { bg: '#16a34a', text: '#fff' };
                case 'not interested':
                    return { bg: '#ef4444', text: '#fff' };
                case 'not available':
                    return { bg: '#fecaca', text: '#000' };
                case 'duplicate':
                case 'duplicate entry':
                    return { bg: '#64748b', text: '#fff' };
            }

            // Fallback to comments
            if (comments.includes('not available')) {
                return { bg: '#fecaca', text: '#000' };
            }
            if (comments.includes('not interested')) {
                return { bg: '#ef4444', text: '#fff' };
            }
            if (comments.includes('deal confirmed') || comments.includes('confirmed')) {
                return { bg: '#16a34a', text: '#fff' };
            }
            if (comments.includes('quotation sent') || comments.includes('happy to proceed')) {
                return { bg: '#d9ead3', text: '#000' };
            }
            if (meetingBooked === 1) {
                return { bg: '#fff2cc', text: '#000' };
            }
            return { bg: '#ffffff', text: '#000' };
        }

        function applyRowStyling(row, status) {
            const statusLower = String(status || 'fresh').toLowerCase().trim();
            let bgColor = '#ffffff';
            let textColor = '#000';

            switch (statusLower) {
                case 'fresh':
                    bgColor = '#ffffff';
                    textColor = '#000';
                    break;
                case 'followup initiated':
                    bgColor = '#ffffff';
                    textColor = '#000';
                    break;
                case 'contact initiated':
                case 'discussion in progress':
                    bgColor = '#fff2cc';
                    textColor = '#000';
                    break;
                case 'quotation sent':
                case 'happy to proceed':
                    bgColor = '#d9ead3';
                    textColor = '#000';
                    break;
                case 'deal confirmed':
                case 'confirmed':
                    bgColor = '#16a34a';
                    textColor = '#fff';
                    break;
                case 'not interested':
                    bgColor = '#ef4444';
                    textColor = '#fff';
                    break;
                case 'duplicate entry':
                case 'duplicate':
                    bgColor = '#64748b';
                    textColor = '#fff';
                    break;
                case 'not available':
                    bgColor = '#fecaca';
                    textColor = '#000';
                    break;
            }

            row.style.backgroundColor = bgColor;
            row.style.color = textColor;
            row.dataset.status = statusLower;
        }

        function getRoleHeaderLabel(role) {
            const normalizedRole = String(role || '').trim().toLowerCase();
            if (normalizedRole.includes('exhibitor')) return 'Interest';
            if (normalizedRole.includes('speaker')) return 'Designation';
            if (normalizedRole.includes('investor') || normalizedRole.includes('pitch')) return 'Investor Role';
            if (normalizedRole.includes('sponsor') || normalizedRole.includes('partner')) return 'Sponsor Role';
            return 'Interest';
        }

        function updateDynamicColumns(role) {
            const normalizedRole = String(role || '').toLowerCase();
            let cols = ['Lead Source', 'Assigned To', 'Show', 'Company Page', 'Personal LinkedIn'];
            let roleHeader = 'Interest';
            
            if (normalizedRole.includes('exhibitor')) {
                cols = ['Lead Source', 'Company Page', 'Stand Size', 'Amount', 'Payment Status'];
                roleHeader = 'Interest';
            } else if (normalizedRole.includes('speaker')) {
                cols = ['Designation', 'Meeting Booked', 'Personal LinkedIn', 'Company LinkedIn', 'LinkedIn Headline'];
                roleHeader = 'Designation';
            } else if (normalizedRole === 'investors' || normalizedRole.includes('pitch')) {
                cols = ['Pitch Deck URL', 'Time Allocated', 'Pitch Guideline', 'Company LinkedIn', 'Stand Size'];
                roleHeader = 'Investor Role';
            } else if (normalizedRole.includes('sponsor') || normalizedRole.includes('partner')) {
                cols = ['Designation', 'Company LinkedIn', 'Welcome Email', 'Welcome Message', 'Show'];
                roleHeader = 'Sponsor Role';
            }
            
            const roleHeaderEl = document.getElementById('roleColHeader');
            if (roleHeaderEl) {
                roleHeaderEl.textContent = roleHeader;
            }
            const dynamicCol1 = document.getElementById('dynamic-col-1');
            if (dynamicCol1) {
                if (normalizedRole.includes('speaker')) {
                    dynamicCol1.style.display = 'none';
                    dynamicCol1.textContent = '';
                } else {
                    dynamicCol1.style.display = '';
                    dynamicCol1.textContent = cols[0] || 'Lead Source';
                }
            }
            const dynamicCol2 = document.getElementById('dynamic-col-2');
            if (dynamicCol2) {
                dynamicCol2.textContent = cols[1] || 'Assigned To';
            }
            const dynamicCol3 = document.getElementById('dynamic-col-3');
            if (dynamicCol3) {
                if (cols[2]) {
                    dynamicCol3.style.display = '';
                    dynamicCol3.textContent = cols[2];
                } else {
                    dynamicCol3.style.display = 'none';
                }
            }
            const dynamicCol4 = document.getElementById('dynamic-col-4');
            if (dynamicCol4) {
                if (cols[3]) {
                    dynamicCol4.style.display = '';
                    dynamicCol4.textContent = cols[3];
                } else {
                    dynamicCol4.style.display = 'none';
                }
            }
            const dynamicCol5 = document.getElementById('dynamic-col-5');
            if (dynamicCol5) {
                if (cols[4]) {
                    dynamicCol5.style.display = '';
                    dynamicCol5.textContent = cols[4];
                } else {
                    dynamicCol5.style.display = 'none';
                }
            }
        }

        function getDynamicColumnsHTML(lead, role) {
            const normalizedRole = String(role || '').toLowerCase();
            const escape = (str) => {
                const div = document.createElement('div');
                div.textContent = str || '-';
                return div.innerHTML;
            };

            const assignedOptions = getAssignedToOptions();
            const assignedValue = lead.assigned_to || lead.assignedTo || 'Unassigned';
            const replyStatus = lead.reply_status || lead.status || 'fresh';
            const personName = getDisplayName(lead);
            const companyLinkedIn = lead.company_linkedin || lead.linkedin || '';
            const personalLinkedIn = lead.personal_linkedin || lead.linkedin || '';
            const amountValue = lead.amount || lead.amount_incl_vat || '';
            const sumupLinkValue = lead.sumup_custom_link || lead.sumup_link || '';
            const callCount = (lead.call_count ?? 0);
            const whatsappCount = (lead.whatsapp_count ?? 0);
            const emailCount = (lead.email_count ?? 0);
            const companyWebsiteValue = lead.company_website || lead.website_update || lead.company_website || '';
            const assignedSelect = `
                <div class="assigned-to-select-wrap">
                    <select data-field="assigned_to" class="assigned-to-dropdown">
                        ${assignedOptions.map(option => `<option value="${escape(option)}"${option === assignedValue ? ' selected' : ''}>${escape(option)}</option>`).join('')}
                    </select>
                    <button type="button" class="assigned-to-edit-btn" title="Manage assignees">✎</button>
                </div>
            `;

            let col1 = `<td contenteditable="true" data-field="lead_source">${escape(lead.lead_source || '-')}</td>`;
            let col2 = `<td class="assigned-to-cell">${assignedSelect}</td>`;
            let col3 = `<td contenteditable="true" data-field="show_name">${escape(lead.show_name || '-')}</td>`;
            let col4 = `<td contenteditable="true" data-field="company_linkedin">${escape(lead.company_linkedin || '-')}</td>`;
            let col5 = `<td contenteditable="true" data-field="personal_linkedin">${escape(lead.personal_linkedin || '-')}</td>`;
            
            if (normalizedRole.includes('exhibitor')) {
                col1 = `<td contenteditable="true" data-field="lead_source">${escape(lead.lead_source || '-')}</td>`;
                col2 = `<td contenteditable="true" data-field="company_linkedin">${escape(lead.company_linkedin || '-')}</td>`;
                col3 = `<td contenteditable="true" data-field="stand_size">${escape(lead.stand_size || '-')}</td>`;
                col4 = `<td contenteditable="true" data-field="amount">${escape(lead.amount || '-')}</td>`;
                col5 = `<td contenteditable="true" data-field="payment_status">${escape(lead.payment_status || '-')}</td>`;
            } else if (normalizedRole.includes('speaker')) {
                col1 = `<td style="display:none"></td>`;
                col2 = `<td contenteditable="true" data-field="meeting_booked">${escape(lead.meeting_booked ? '✓' : '✗')}</td>`;
                col3 = `<td contenteditable="true" data-field="personal_linkedin">${escape(lead.personal_linkedin || '-')}</td>`;
                col4 = `<td contenteditable="true" data-field="company_linkedin">${escape(lead.company_linkedin || '-')}</td>`;
                col5 = `<td contenteditable="true" data-field="linkedin_headline">${escape(lead.linkedin_headline || '-')}</td>`;
            } else if (normalizedRole.includes('pitch')) {
                col1 = `<td contenteditable="true" data-field="pitch_deck_url">${escape(lead.pitch_deck_url || '-')}</td>`;
                col2 = `<td contenteditable="true" data-field="time_allocated">${escape(lead.time_allocated || '-')}</td>`;
                col3 = `<td contenteditable="true" data-field="pitch_guideline">${escape(lead.pitch_guideline || '-')}</td>`;
                col4 = `<td contenteditable="true" data-field="company_linkedin">${escape(lead.company_linkedin || '-')}</td>`;
                col5 = `<td contenteditable="true" data-field="stand_size">${escape(lead.stand_size || '-')}</td>`;
            } else if (normalizedRole.includes('sponsor') || normalizedRole.includes('partner')) {
                col1 = `<td contenteditable="true" data-field="designation">${escape(lead.designation || '-')}</td>`;
                col2 = `<td contenteditable="true" data-field="company_linkedin">${escape(lead.company_linkedin || '-')}</td>`;
                col3 = `<td contenteditable="true" data-field="welcome_email">${escape(lead.welcome_email || '-')}</td>`;
                col4 = `<td contenteditable="true" data-field="welcome_msg">${escape(lead.welcome_msg || '-')}</td>`;
                col5 = `<td contenteditable="true" data-field="show_name">${escape(lead.show_name || '-')}</td>`;
            }
            
            return `${col1}${col2}${col3}${col4}${col5}`;
        }

        let assignedToOptionsState = ['Nagendra Mishra', 'Prateek Sahni', 'James Benge', 'Unassigned'];

        function getAssignedToOptions() {
            return assignedToOptionsState.slice();
        }

        function initAssignedToManagement() {
            document.body.addEventListener('click', (event) => {
                const target = event.target;
                if (target instanceof HTMLElement && target.classList.contains('assigned-to-edit-btn')) {
                    const dropdown = target.closest('.assigned-to-cell')?.querySelector('.assigned-to-dropdown');
                    if (!dropdown) return;
                    event.preventDefault();
                    event.stopPropagation();
                    showAssignedToManager(dropdown);
                }
            });
        }

        function showAssignedToManager(dropdown) {
            const existing = document.getElementById('assignedToManagerPopup');
            if (existing) {
                existing.remove();
            }

            const options = getAssignedToOptions();
            const container = document.createElement('div');
            container.id = 'assignedToManagerPopup';
            container.className = 'assigned-to-manager-popup';
            container.innerHTML = `
                <div class="assigned-to-manager-header">
                    <span>Manage Assignees</span>
                    <button type="button" class="assigned-to-manager-close">✕</button>
                </div>
                <div class="assigned-to-manager-list">
                    ${options.map(option => `
                        <label class="assigned-to-manager-item">
                            <input type="radio" name="assignedToManagerOption" value="${option}">
                            <span>${option}</span>
                        </label>
                    `).join('')}
                </div>
                <div class="assigned-to-manager-actions">
                    <button type="button" class="assigned-to-manager-add">+ Add</button>
                    <button type="button" class="assigned-to-manager-delete">– Delete</button>
                </div>
            `;

            document.body.appendChild(container);
            container.style.position = 'fixed';
            container.style.zIndex = '9999';

            // Anchor popup below (or above) the dropdown it belongs to
            const wrap = dropdown.closest('.assigned-to-select-wrap');
            const rect = (wrap || dropdown).getBoundingClientRect();
            const popupW = 240;
            let left = Math.round(rect.left);
            if (left + popupW > window.innerWidth - 12) left = window.innerWidth - popupW - 12;
            if (left < 8) left = 8;
            const spaceBelow = window.innerHeight - rect.bottom - 8;
            const spaceAbove = rect.top - 8;
            const popupH = 300;
            if (spaceBelow >= popupH || spaceBelow >= spaceAbove) {
                container.style.top = (rect.bottom + 4) + 'px';
            } else {
                container.style.bottom = (window.innerHeight - rect.top + 4) + 'px';
            }
            container.style.left = left + 'px';

            const closeBtn = container.querySelector('.assigned-to-manager-close');
            if (closeBtn) {
                closeBtn.addEventListener('click', () => container.remove());
            }

            // Close on outside click
            const outsideHandler = (e) => {
                if (!container.contains(e.target) && !e.target.classList.contains('assigned-to-edit-btn')) {
                    container.remove();
                    document.removeEventListener('mousedown', outsideHandler, true);
                }
            };
            setTimeout(() => document.addEventListener('mousedown', outsideHandler, true), 0);

            const addBtn = container.querySelector('.assigned-to-manager-add');
            const deleteBtn = container.querySelector('.assigned-to-manager-delete');

            addBtn?.addEventListener('click', () => {
                const name = prompt('Enter the name of a new assignee:');
                if (name && name.trim()) {
                    addAssignedToOption(name.trim());
                    refreshAssignedToDropdowns();
                    // Refresh list inside popup
                    const list = container.querySelector('.assigned-to-manager-list');
                    if (list) {
                        list.innerHTML = getAssignedToOptions().map(option => `
                            <label class="assigned-to-manager-item">
                                <input type="radio" name="assignedToManagerOption" value="${option}">
                                <span>${option}</span>
                            </label>
                        `).join('');
                    }
                }
            });

            deleteBtn?.addEventListener('click', () => {
                const checked = container.querySelector('input[name="assignedToManagerOption"]:checked');
                if (!checked) {
                    alert('Select a name to delete.');
                    return;
                }
                const value = checked.value;
                if (value === 'Unassigned') {
                    alert('Cannot remove Unassigned.');
                    return;
                }
                if (confirm(`Remove ${value} from assignee list?`)) {
                    removeAssignedToOption(value);
                    refreshAssignedToDropdowns();
                    container.remove();
                }
            });
        }

        function addAssignedToOption(name) {
            if (!assignedToOptionsState.includes(name)) {
                assignedToOptionsState.splice(assignedToOptionsState.length - 1, 0, name);
            }
        }

        function removeAssignedToOption(name) {
            const index = assignedToOptionsState.indexOf(name);
            if (index !== -1) {
                assignedToOptionsState.splice(index, 1);
            }
        }

        function refreshAssignedToDropdowns() {
            document.querySelectorAll('.assigned-to-cell').forEach(cell => {
                const dropdown = cell.querySelector('.assigned-to-dropdown');
                if (!dropdown) return;
                const current = dropdown.value;
                dropdown.innerHTML = getAssignedToOptions().map(option => `
                    <option value="${option}">${option}</option>
                `).join('');
                if (getAssignedToOptions().includes(current)) {
                    dropdown.value = current;
                }
            });
        }

        function updatePagination(page, totalPages, totalCount) {
            const container = document.getElementById('paginationContainer');
            container.innerHTML = '';

            const go = (p) => { currentPage = p; loadLeadsTable(currentRole, currentPage, '', '', currentShow); };

            // ← Prev
            const prevBtn = document.createElement('button');
            prevBtn.className = 'pagination-btn';
            prevBtn.textContent = '←';
            prevBtn.title = 'Previous page';
            prevBtn.disabled = page <= 1;
            prevBtn.onclick = () => go(page - 1);
            container.appendChild(prevBtn);

            // Page number buttons with ellipsis
            // Always show: first, last, current ±2, and last 3 pages
            const pageSet = new Set();
            pageSet.add(1);
            pageSet.add(totalPages);
            for (let p = Math.max(1, page - 2); p <= Math.min(totalPages, page + 2); p++) pageSet.add(p);
            // Last 3 pages
            for (let p = Math.max(1, totalPages - 2); p <= totalPages; p++) pageSet.add(p);

            const pages = Array.from(pageSet).sort((a, b) => a - b);
            let prev = 0;
            pages.forEach(p => {
                if (p - prev > 1) {
                    const dots = document.createElement('span');
                    dots.className = 'pagination-ellipsis';
                    dots.textContent = '…';
                    container.appendChild(dots);
                }
                const btn = document.createElement('button');
                btn.className = 'pagination-btn' + (p === page ? ' active' : '');
                btn.textContent = p;
                btn.onclick = () => go(p);
                container.appendChild(btn);
                prev = p;
            });

            // → Next
            const nextBtn = document.createElement('button');
            nextBtn.className = 'pagination-btn';
            nextBtn.textContent = '→';
            nextBtn.title = 'Next page';
            nextBtn.disabled = page >= totalPages;
            nextBtn.onclick = () => go(page + 1);
            container.appendChild(nextBtn);

            // Info
            const info = document.createElement('span');
            info.className = 'pagination-info';
            const start = (page - 1) * leadsPerPage + 1;
            const end = Math.min(page * leadsPerPage, totalCount);
            info.textContent = `${start}–${end} of ${totalCount}`;
            container.appendChild(info);

            // Per-page dropdown
            const label = document.createElement('span');
            label.className = 'per-page-label';
            label.textContent = 'Per page:';
            container.appendChild(label);

            const sel = document.createElement('select');
            sel.className = 'per-page-select';
            [5, 10, 25, 100].forEach(n => {
                const opt = document.createElement('option');
                opt.value = n;
                opt.textContent = n;
                if (n === leadsPerPage) opt.selected = true;
                sel.appendChild(opt);
            });
            sel.onchange = () => {
                leadsPerPage = parseInt(sel.value, 10);
                currentPage = 1;
                loadLeadsTable(currentRole, currentPage, '', '', currentShow);
            };
            container.appendChild(sel);
        }

        function filterTableData() {
            const statusSelect = document.getElementById('statusFilter');
            if (statusSelect) {
                const selectedStatus = String(statusSelect.value || '').trim();
                dashboardFilterState.status = selectedStatus ? [selectedStatus] : [];
                renderFilterOptions('status');
                updateStatusFilterPillLabel();
            }
            currentPage = 1;
            loadDashboardData();
        }

        let followupCalendarState = {
            currentYear: new Date().getFullYear(),
            currentMonth: new Date().getMonth(),
            startDate: null,
            endDate: null,
            selectingEnd: false
        };

        function openFollowupRangePicker() {
            followupCalendarState.currentYear = new Date().getFullYear();
            followupCalendarState.currentMonth = new Date().getMonth();
            renderFollowupCalendar();
            const overlay = document.getElementById('followupCalendarOverlay');
            const button = document.getElementById('followupDatePickerButton');
            if (overlay && button) {
                // move overlay to body so it's not clipped by containers
                if (overlay.parentElement !== document.body) {
                    document.body.appendChild(overlay);
                }
                const rect = button.getBoundingClientRect();
                overlay.style.position = 'absolute';
                overlay.style.left = `${Math.max(8, rect.left + window.scrollX)}px`;
                overlay.style.top = `${rect.bottom + window.scrollY + 12}px`;
                overlay.hidden = false;
                // if overlay goes below viewport, scroll the page so it's visible
                const oRect = overlay.getBoundingClientRect();
                if (oRect.bottom > window.innerHeight) {
                    window.scrollBy({ top: oRect.bottom - window.innerHeight + 16, behavior: 'smooth' });
                }
            } else if (overlay) {
                overlay.hidden = false;
            }
        }

        function closeFollowupRangePicker() {
            const overlay = document.getElementById('followupCalendarOverlay');
            if (overlay) {
                overlay.hidden = true;
                overlay.style.left = '';
                overlay.style.top = '';
                overlay.style.position = '';
            }
        }

        function renderFollowupCalendar() {
            const daysContainer = document.getElementById('calendarDays');
            const monthYearSpan = document.getElementById('calendarMonthYear');
            daysContainer.innerHTML = '';

            const monthNames = ['January', 'February', 'March', 'April', 'May', 'June',
                'July', 'August', 'September', 'October', 'November', 'December'];
            monthYearSpan.textContent = `${monthNames[followupCalendarState.currentMonth]} ${followupCalendarState.currentYear}`;

            const firstDay = new Date(followupCalendarState.currentYear, followupCalendarState.currentMonth, 1).getDay();
            const daysInMonth = new Date(followupCalendarState.currentYear, followupCalendarState.currentMonth + 1, 0).getDate();

            for (let i = 0; i < firstDay; i++) {
                const emptyCell = document.createElement('div');
                emptyCell.className = 'calendar-day empty';
                daysContainer.appendChild(emptyCell);
            }

            const today = new Date();
            const todayDate = today.getDate();
            const todayMonth = today.getMonth();
            const todayYear = today.getFullYear();

            for (let day = 1; day <= daysInMonth; day++) {
                const dayCell = document.createElement('button');
                dayCell.type = 'button';
                dayCell.className = 'calendar-day';
                dayCell.textContent = day;

                const dateObj = new Date(followupCalendarState.currentYear, followupCalendarState.currentMonth, day);
                const dateStr = `${followupCalendarState.currentYear}-${String(followupCalendarState.currentMonth + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;

                if (todayYear === followupCalendarState.currentYear && todayMonth === followupCalendarState.currentMonth && day === todayDate) {
                    dayCell.classList.add('today');
                }

                if (followupCalendarState.startDate === dateStr) {
                    dayCell.classList.add('start-date');
                } else if (followupCalendarState.endDate === dateStr) {
                    dayCell.classList.add('end-date');
                } else if (followupCalendarState.startDate && followupCalendarState.endDate) {
                    if (dateStr > followupCalendarState.startDate && dateStr < followupCalendarState.endDate) {
                        dayCell.classList.add('in-range');
                    }
                }

                dayCell.addEventListener('click', (e) => { e.stopPropagation(); selectFollowupDate(dateStr); });
                daysContainer.appendChild(dayCell);
            }

            updateFollowupRangeDisplay();
        }

        function selectFollowupDate(dateStr) {
            const startInput = document.getElementById('followupStartDate');
            const endInput = document.getElementById('followupEndDate');

            // If no start selected, or a full range already exists, start a new selection
            if (!followupCalendarState.startDate || (followupCalendarState.startDate && followupCalendarState.endDate)) {
                followupCalendarState.startDate = dateStr;
                followupCalendarState.endDate = null;
                followupCalendarState.selectingEnd = true;
                if (startInput) startInput.value = followupCalendarState.startDate;
                if (endInput) endInput.value = '';
                // Ensure the overlay remains visible so user can select the end date
                const overlay = document.getElementById('followupCalendarOverlay');
                if (overlay) overlay.hidden = false;
            } else if (!followupCalendarState.endDate) {
                if (dateStr < followupCalendarState.startDate) {
                    followupCalendarState.endDate = followupCalendarState.startDate;
                    followupCalendarState.startDate = dateStr;
                } else {
                    followupCalendarState.endDate = dateStr;
                }
                if (startInput) startInput.value = followupCalendarState.startDate;
                if (endInput) endInput.value = followupCalendarState.endDate;
                filterTableData();
                closeFollowupRangePicker();
            }
            renderFollowupCalendar();
        }

        function prevFollowupMonth() {
            followupCalendarState.currentMonth--;
            if (followupCalendarState.currentMonth < 0) {
                followupCalendarState.currentMonth = 11;
                followupCalendarState.currentYear--;
            }
            renderFollowupCalendar();
        }

        function nextFollowupMonth() {
            followupCalendarState.currentMonth++;
            if (followupCalendarState.currentMonth > 11) {
                followupCalendarState.currentMonth = 0;
                followupCalendarState.currentYear++;
            }
            renderFollowupCalendar();
        }

        function updateFollowupRangeDisplay() {
            const display = document.getElementById('selectedDateRange');
            if (followupCalendarState.startDate && followupCalendarState.endDate) {
                display.textContent = `${followupCalendarState.startDate} — ${followupCalendarState.endDate}`;
            } else if (followupCalendarState.startDate) {
                display.textContent = `Start: ${followupCalendarState.startDate} — select end date`;
            } else {
                display.textContent = '';
            }
        }

        function clearFollowupRange() {
            followupCalendarState.startDate = null;
            followupCalendarState.endDate = null;
            followupCalendarState.selectingEnd = false;
            document.getElementById('followupStartDate').value = '';
            document.getElementById('followupEndDate').value = '';
            renderFollowupCalendar();
            filterTableData();
            closeFollowupRangePicker();
        }

        document.addEventListener('click', (event) => {
            const overlay = document.getElementById('followupCalendarOverlay');
            const button = document.getElementById('followupDatePickerButton');
            if (!overlay || overlay.hidden) {
                return;
            }
            if (button.contains(event.target) || overlay.contains(event.target)) {
                return;
            }
            closeFollowupRangePicker();
        });

        function normalizeLeadStatus(value) {
            const status = String(value || '').toLowerCase().trim();
            const mapping = {
                'contact initiated': 'discussion in progress',
                'contacted': 'discussion in progress',
                'discussion': 'discussion in progress',
                'happy to proceed': 'quotation sent',
                'follow-up initiated': 'followup initiated',
                'quotation': 'quotation sent',
                'quoted': 'quotation sent',
                'confirmed': 'deal confirmed',
                'duplicate': 'duplicate entry'
            };
            return mapping[status] || status;
        }

        function renderStatusOptions(selected) {
            const statuses = ['fresh', 'followup initiated', 'discussion in progress', 'quotation sent', 'deal confirmed', 'not interested', 'duplicate entry'];
            const normalizedSelected = normalizeLeadStatus(selected);
            return statuses.map(status => {
                const escaped = status.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                return `<option value="${escaped}"${status === normalizedSelected ? ' selected' : ''}>${escaped}</option>`;
            }).join('');
        }

        function escapeAttribute(value) {
            return String(value || '')
                .replace(/&/g, '&amp;')
                .replace(/"/g, '&quot;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
        }

        let activeCommentTarget = null;

        function formatDateDisplay(iso) {
            if (!iso || iso === '-') return '-';
            const d = new Date((iso + '').substring(0, 10) + 'T00:00:00');
            if (isNaN(d)) return iso;
            return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'long', year: 'numeric' });
        }

        function truncateCommentText(value, length = 40) {
            if (!value) return 'No comments';
            const text = String(value).replace(/\s+/g, ' ').trim();
            if (text.length <= length) return text;
            return text.slice(0, length) + '...';
        }

        function updateCommentButtonDisplay(row, value) {
            if (!row) return;
            const button = row.querySelector('.comment-cell-action');
            if (!button) return;
            const nextValue = value || '';
            button.textContent = nextValue ? truncateCommentText(nextValue, 40) : 'No comments';
            button.dataset.comment = nextValue;
            button.setAttribute('title', nextValue || 'No comments');
        }

        function openCommentModal(email, commentValue, row, triggerButton) {
            const overlay = document.getElementById('commentModalOverlay');
            const textarea = document.getElementById('commentModalInput');
            if (!overlay || !textarea) return;
            activeCommentTarget = { email: email || '', row: row || null };
            textarea.value = commentValue || '';

            if (triggerButton) {
                const rect = triggerButton.getBoundingClientRect();
                const width = 320;
                const viewportWidth = window.innerWidth;
                const viewportHeight = window.innerHeight;
                let left = rect.right + 8;
                let top = rect.top;

                if (left + width > viewportWidth - 12) {
                    left = Math.max(12, rect.left - width - 8);
                }
                if (top + 220 > viewportHeight - 12) {
                    top = Math.max(12, viewportHeight - 240);
                }

                overlay.style.left = `${Math.max(12, left)}px`;
                overlay.style.top = `${Math.max(12, top)}px`;
            }

            overlay.style.display = 'block';
            overlay.hidden = false;
            textarea.focus();
            textarea.setSelectionRange(textarea.value.length, textarea.value.length);
        }

        function closeCommentModal() {
            const overlay = document.getElementById('commentModalOverlay');
            if (!overlay) return;
            overlay.hidden = true;
            overlay.style.display = 'none';
            activeCommentTarget = null;
        }

        async function saveCommentModal() {
            const overlay = document.getElementById('commentModalOverlay');
            const textarea = document.getElementById('commentModalInput');
            if (!overlay || !textarea) return;
            const value = textarea.value;
            const target = activeCommentTarget || {};
            const row = target.row;
            let email = target.email || '';

            if (!email && row) {
                const placeholderEmail = `lead-${Date.now()}-${Math.random().toString(36).slice(2, 8)}@temp.local`;
                const created = await createLead(placeholderEmail, row);
                if (created && created.status === 'success') {
                    email = created.lead.email;
                    row.dataset.email = email;
                    const button = row.querySelector('.comment-cell-action');
                    if (button) {
                        button.dataset.email = email;
                    }
                } else {
                    showNotification('Unable to create lead before saving comments', 'error');
                    return;
                }
            }

            if (!email) {
                showNotification('No lead email is available to save comments', 'error');
                return;
            }

            const button = row ? row.querySelector('.comment-cell-action') : null;
            const saved = await saveLeadField(email, 'comments', value, row, button, false);
            if (saved !== false) {
                if (row) {
                    updateCommentButtonDisplay(row, value);
                }
                closeCommentModal();
            }
        }

        document.addEventListener('click', (event) => {
            const button = event.target && event.target.closest('.comment-cell-action');
            if (button) {
                event.preventDefault();
                openCommentModal(button.dataset.email || '', button.dataset.comment || '', button.closest('tr'), button);
                return;
            }

            const overlay = document.getElementById('commentModalOverlay');
            if (overlay && !overlay.contains(event.target) && !overlay.hidden) {
                closeCommentModal();
            }
        });

        async function addNewLeadRow() {
            const tbody = document.getElementById('leadsTableBody');
            if (!tbody) return;

            const tr = document.createElement('tr');
            tr.dataset.status = 'fresh';
            tr.dataset.email = '';
            
// Build the fixed lead row columns for the new lead entry.
            const escape = (str) => {
                const div = document.createElement('div');
                div.textContent = str || '';
                return div.innerHTML;
            };
            const assignedOptions = getAssignedToOptions();
            const assignedValue = 'Unassigned';
            const assignedSelect = `
                <div class="assigned-to-select-wrap">
                    <select data-field="assigned_to" class="assigned-to-dropdown">
                        ${assignedOptions.map(option => `<option value="${escape(option)}"${option === assignedValue ? ' selected' : ''}>${escape(option)}</option>`).join('')}
                    </select>
                    <button type="button" class="assigned-to-edit-btn" title="Manage assignees">✎</button>
                </div>
            `;
            const initialLeadDateValue = new Date().toISOString().slice(0, 10);
            const initialLeadDateDisplay = formatDateDisplay(initialLeadDateValue);
            tr.innerHTML = `
                <td class="assigned-to-cell">${assignedSelect}</td>
                <td class="date-picker-cell"><span class="date-display-text">${initialLeadDateDisplay}</span><input type="date" data-field="lead_date" value="${initialLeadDateValue}"></td>
                <td contenteditable="true" data-field="lead_source"></td>
                <td contenteditable="true" data-field="name"></td>
                <td contenteditable="true" data-field="company_name"></td>
                <td contenteditable="true" data-field="mobile"></td>
                <td contenteditable="true" data-field="designation"></td>
                <td contenteditable="true" data-field="email" style="min-width:160px;font-style:italic;color:#9ca3af;" data-placeholder="Enter email to save..."></td>
                <td contenteditable="true" data-field="interested_in"></td>
                <td contenteditable="true" data-field="show_name"></td>
                <td class="date-picker-cell"><span class="date-display-text">-</span><input type="date" data-field="next_followup" value=""></td>
                <td>
                    <select data-field="reply_status" class="status-dropdown">
                        ${renderStatusOptions('fresh')}
                    </select>
                </td>
                <td class="comment-cell">
                    <button type="button" class="comment-cell-action" data-email="" data-comment="" title="Add comments">Add comments</button>
                </td>
                <td contenteditable="true" data-field="email_count">0</td>
                <td contenteditable="true" data-field="call_count">0</td>
                <td contenteditable="true" data-field="whatsapp_count">0</td>
                <td contenteditable="true" data-field="company_website"></td>
                <td contenteditable="true" data-field="personal_linkedin"></td>
                <td contenteditable="true" data-field="stand_size"></td>
                <td contenteditable="true" data-field="payment_method"></td>
                <td contenteditable="true" data-field="amount"></td>
                <td contenteditable="true" data-field="payment_status"></td>
                <td>
                    <div class="sumup-input-container">
                        <input type="text"
                               class="sumup-input"
                               placeholder="Paste SumUp link..."
                               value=""
                               title="Paste custom SumUp discount link here"
                               onblur="saveSumUpLink(this.closest('tr').dataset.email || '', this)">
                    </div>
                </td>
            `;

            tbody.insertBefore(tr, tbody.firstChild);
            applyRowStyling(tr, 'fresh');

            // Focus the email cell so the user knows to fill it in
            const emailCell = tr.querySelector('[data-field="email"]');
            if (emailCell) {
                emailCell.focus();
                // Clear placeholder styling on focus
                emailCell.addEventListener('focus', () => { emailCell.style.fontStyle = ''; emailCell.style.color = ''; }, { once: true });
            }
            showNotification('✏️ New row added — fill in all details, then set the Next Followup date to save.', 'success');

            // Remove the row automatically if the user leaves it entirely empty
            let cleanupTimer = null;
            tr.addEventListener('focusout', () => {
                clearTimeout(cleanupTimer);
                cleanupTimer = setTimeout(() => {
                    // once saved to DB, don't auto-remove
                    if (tr.dataset.email) return;
                    const cells = tr.querySelectorAll('[data-field]');
                    let anyFilled = false;
                    cells.forEach(c => {
                        const text = c.tagName === 'INPUT' ? c.value : c.textContent;
                        if (text && text.trim() !== '' && text.trim() !== '0') anyFilled = true;
                    });
                    const sumupInput = tr.querySelector('.sumup-input');
                    if (sumupInput && sumupInput.value.trim() !== '') anyFilled = true;
                    if (!anyFilled && !tr.dataset.pendingEmail) {
                        tr.remove();
                    }
                }, 300);
            });

        }

        function enableInlineEditing() {
            const tbody = document.getElementById('leadsTableBody');
            if (!tbody) return;

            tbody.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' && event.target.isContentEditable) {
                    event.preventDefault();
                    event.target.blur();
                }
            });

            tbody.addEventListener('blur', async (event) => {
                const cell = event.target;
                if (!(cell instanceof HTMLElement) || !cell.isContentEditable) return;
                const field = cell.dataset.field;
                if (!field) return;

                const row = cell.closest('tr');
                if (!row) return;
                const email = row.dataset.email;
                const value = cell.textContent.trim();

                // New unsaved row — don't touch the DB on blur.
                // Just remember the email locally so other blur handlers can see it.
                if (!email) {
                    if (field === 'email' && value !== '') {
                        if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(value)) {
                            showNotification('Please enter a valid email address', 'error');
                            cell.focus();
                            return;
                        }
                        row.dataset.pendingEmail = value;
                        cell.style.fontStyle = '';
                        cell.style.color = '';
                    }
                    // All other fields on unsaved rows: just let the user type freely — no DB call.
                    return;
                }

                // For existing leads, proceed to save
                if (email) {
                    await saveLeadField(email, field, value, row, cell);
                }
            }, true);

            tbody.addEventListener('change', async (event) => {
                const target = event.target;
                if (!(target instanceof HTMLElement)) return;
                const row = target.closest('tr');
                if (!row) return;
                const email = row.dataset.email;
                const field = target.dataset.field;

                // ── New unsaved row ──────────────────────────────────────────
                if (!email) {
                    if (field === 'lead_date' && target.type === 'date') {
                        // Just update the display text; no DB save yet
                        const span = target.closest('td')?.querySelector('.date-display-text');
                        if (span) span.textContent = formatDateDisplay(target.value) || '-';
                        return;
                    }
                    if (field === 'next_followup' && target.type === 'date') {
                        // Update display text first
                        const span = target.closest('td')?.querySelector('.date-display-text');
                        if (span) span.textContent = formatDateDisplay(target.value) || '-';

                        // Validate email is present
                        const pendingEmail = row.dataset.pendingEmail || '';
                        if (!pendingEmail) {
                            showNotification('Please fill in the email address first', 'error');
                            return;
                        }

                        // Collect all filled fields from the row
                        const leadDateInput = row.querySelector('input[data-field="lead_date"]');
                        const finalLeadDate = leadDateInput ? leadDateInput.value : '';
                        const nameCell = row.querySelector('[data-field="name"]');
                        const nameValue = nameCell ? nameCell.textContent.trim() : '';

                        // Create the lead record
                        let created;
                        try {
                            const form = new FormData();
                            form.append('action', 'create_lead');
                            form.append('email', pendingEmail);
                            form.append('interested_in', currentRole && currentRole !== 'all' ? currentRole : '');
                            if (nameValue) form.append('name', nameValue);
                            if (finalLeadDate) form.append('lead_date', finalLeadDate);
                            const resp = await fetch('staff-dashboard.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: form });
                            created = await resp.json();
                        } catch (e) {
                            showNotification('Network error creating lead', 'error');
                            return;
                        }
                        if (!created || created.status !== 'success') {
                            showNotification('Unable to create lead: ' + (created?.message || 'unknown'), 'error');
                            return;
                        }
                        const createdEmail = created.lead.email;
                        row.dataset.email = createdEmail;
                        delete row.dataset.pendingEmail;

                        // Save every other filled field (skip email & name already saved via createLead)
                        const fieldsToSave = [];
                        row.querySelectorAll('[data-field]').forEach(c => {
                            const f = c.dataset.field;
                            if (!f || f === 'email' || f === 'name') return;
                            if (c.tagName === 'INPUT' && c.type === 'date') {
                                if (c.value) fieldsToSave.push({ field: f, value: c.value, cell: c });
                            } else if (c.tagName === 'SELECT') {
                                if (c.value) fieldsToSave.push({ field: f, value: c.value, cell: c });
                            } else if (c.isContentEditable) {
                                const v = c.textContent.trim();
                                if (v && v !== '0') fieldsToSave.push({ field: f, value: v, cell: c });
                            }
                        });
                        for (let i = 0; i < fieldsToSave.length; i++) {
                            const isLast = i === fieldsToSave.length - 1;
                            await saveLeadField(createdEmail, fieldsToSave[i].field, fieldsToSave[i].value, row, fieldsToSave[i].cell, isLast);
                        }
                        if (fieldsToSave.length === 0) {
                            await loadLeadsTable(currentRole, currentPage, '', '', currentShow);
                        }
                        if (typeof window.loadLeads === 'function') window.loadLeads();
                    }
                    if (field === 'assigned_to') {
                        showNotification('Please fill in the next follow-up date to save the lead first.', 'error');
                    }
                    return;
                }

                // ── Existing saved row ───────────────────────────────────────
                if (field === 'reply_status' || field === 'assigned_to') {
                    const value = (target.value || '').trim();
                    if (field === 'reply_status') {
                        row.dataset.status = value;
                        applyRowStyling(row, value);
                    }
                    await saveLeadField(email, field, value, row, target);
                } else if ((field === 'lead_date' || field === 'next_followup') && target.type === 'date') {
                    const value = target.value || '';
                    const span = target.closest('td')?.querySelector('.date-display-text');
                    if (span) span.textContent = formatDateDisplay(value) || '-';
                    await saveLeadField(email, field, value, row, target);
                }
            });
        }

        async function createLead(email, row, leadDate = '') {
            const nameCell = row.querySelector('[data-field="name"]');
            const nameValue = nameCell ? nameCell.textContent.trim() : '';
            const leadDateInput = row.querySelector('input[data-field="lead_date"]');
            const finalLeadDate = leadDate || (leadDateInput ? leadDateInput.value : '');

            const form = new FormData();
            form.append('action', 'create_lead');
            form.append('email', email);
            form.append('interested_in', currentRole && currentRole !== 'all' ? currentRole : '');
            if (nameValue) form.append('name', nameValue);
            if (finalLeadDate) form.append('lead_date', finalLeadDate);

            const resp = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: form
            });
            return await resp.json();
        }

        async function saveLeadField(email, field, value, row, cell, shouldReload = true) {
            const form = new FormData();
            form.append('action', 'save_lead_field');
            form.append('email', email);
            form.append('field', field);
            form.append('value', value);

            try {
                const response = await fetch('staff-dashboard.php', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: form
                });
                const data = await response.json();
                if (data.status === 'success') {
                    showNotification('Saved successfully', 'success');
                    if (field === 'email' && data.updated_email) {
                        row.dataset.email = data.updated_email;
                    }
                    if (field === 'reply_status' || shouldReload) {
                        await loadLeadsTable(currentRole, currentPage, '', '', currentShow);
                    }
                    return true;
                }
                showNotification('Save failed: ' + (data.message || 'Unknown error'), 'error');
                return false;
            } catch (error) {
                console.error(error);
                showNotification('Unable to save changes', 'error');
                return false;
            }
        }

        // ==================== INITIALIZATION ====================
        function initializeLeadFormTriggers() {
            document.addEventListener('click', (event) => {
                const target = event.target && event.target.nodeType === Node.TEXT_NODE ? event.target.parentNode : event.target;
                const leadButton = target && target.closest('.lead-profile-button');
                if (leadButton) {
                    event.preventDefault();
                    event.stopPropagation();
                    openLeadProfilePreview(leadButton.dataset.email);
                    return;
                }

                const msgButton = target && target.closest('.lead-msg-button');
                if (msgButton) {
                    event.preventDefault();
                    event.stopPropagation();
                    if (typeof window.openMessengerForLead === 'function') {
                        window.openMessengerForLead(
                            msgButton.dataset.email   || '',
                            msgButton.dataset.name    || '',
                            msgButton.dataset.company || '',
                            msgButton.dataset.mobile  || ''
                        );
                    }
                    return;
                }

                const button = target && target.closest('.lead-form-trigger');
                if (!button) return;

                event.stopPropagation();
                toggleLeadFormBubble(button, event);
            });
        }

        function openLeadProfilePreview(email) {
            if (!email) {
                showNotification('No email address available for this lead.', 'error');
                return;
            }

            const overlay = document.getElementById('profilePreviewOverlay');
            const iframe = document.getElementById('profilePreviewIframe');
            if (!overlay || !iframe) return;

            iframe.src = 'customer-profile.php?view_lead=' + encodeURIComponent(email);
            overlay.classList.add('open');
            document.body.style.overflow = 'hidden';
        }

        function closeLeadProfilePreview() {
            const overlay = document.getElementById('profilePreviewOverlay');
            const iframe = document.getElementById('profilePreviewIframe');
            if (!overlay || !iframe) return;

            overlay.classList.remove('open');
            iframe.src = 'about:blank';
            document.body.style.overflow = '';
        }

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeLeadProfilePreview();
                closeCommentModal();
            }
        });

        document.addEventListener('DOMContentLoaded', () => {
            initializeSheetContainers();
            initSidebar();
            initializeGoogleIdentityClient();
            initializeDashboardFilters();
            const roleSelect = document.getElementById('dashboardRoleFilter');
            if (roleSelect) {
                roleSelect.value = getRoleOptionValue(currentRole);
            }
            const showSelect = document.getElementById('dashboardShowFilter');
            if (showSelect) {
                showSelect.value = currentShow;
            }
            enableInlineEditing();
            initTableEdgeScroll();
            initCarouselEdgeScroll();
            initAssignedToManagement();
            initDashboardTabs();
            cleanupEmptyRows();
            showHomeView();
            initializeLeadFormTriggers();
            const overlay = document.getElementById('profilePreviewOverlay');
            if (overlay) {
                overlay.addEventListener('click', (event) => {
                    if (event.target === overlay) {
                        closeLeadProfilePreview();
                    }
                });
                const closeButton = document.getElementById('profilePreviewClose');
                if (closeButton) {
                    closeButton.addEventListener('click', closeLeadProfilePreview);
                }
            }
            const commentOverlay = document.getElementById('commentModalOverlay');
            if (commentOverlay) {
                commentOverlay.addEventListener('click', (event) => {
                    if (event.target === commentOverlay) {
                        closeCommentModal();
                    }
                });
            }
            const commentCloseButton = document.getElementById('commentModalClose');
            const commentCancelButton = document.getElementById('commentModalCancel');
            const commentSaveButton = document.getElementById('commentModalSave');
            if (commentCloseButton) {
                commentCloseButton.addEventListener('click', closeCommentModal);
            }
            if (commentCancelButton) {
                commentCancelButton.addEventListener('click', closeCommentModal);
            }
            if (commentSaveButton) {
                commentSaveButton.addEventListener('click', saveCommentModal);
            }
        });

        function initTableEdgeScroll() {
            const wrap = document.getElementById('tableScrollWrap');
            if (!wrap) return;

            const ZONE = 80;
            const MAX_SPEED = 14;
            let rafId = null;
            let scrollDir = 0;

            function scrollStep() {
                if (scrollDir === 0) { rafId = null; return; }
                wrap.scrollLeft += scrollDir * MAX_SPEED * ease(Math.abs(scrollDir));
                rafId = requestAnimationFrame(scrollStep);
            }

            function ease(t) { return t * t; }

            wrap.addEventListener('mousemove', (e) => {
                const rect = wrap.getBoundingClientRect();
                const relX = e.clientX - rect.left;
                const w = rect.width;

                let dir = 0;
                if (relX < ZONE) {
                    dir = -((ZONE - relX) / ZONE);
                    wrap.classList.add('scroll-hint-left');
                    wrap.classList.remove('scroll-hint-right');
                } else if (relX > w - ZONE) {
                    dir = (relX - (w - ZONE)) / ZONE;
                    wrap.classList.add('scroll-hint-right');
                    wrap.classList.remove('scroll-hint-left');
                } else {
                    wrap.classList.remove('scroll-hint-left', 'scroll-hint-right');
                }

                scrollDir = dir;
                if (dir !== 0 && !rafId) {
                    rafId = requestAnimationFrame(scrollStep);
                }
            });

            wrap.addEventListener('mouseleave', () => {
                scrollDir = 0;
                wrap.classList.remove('scroll-hint-left', 'scroll-hint-right');
                if (rafId) { cancelAnimationFrame(rafId); rafId = null; }
            });
        }

        function initCarouselEdgeScroll() {
            const ZONE = 80;
            const MAX_SPEED = 14;

            function attachToCarousel(carousel) {
                const wrapper = carousel.closest('.show-carousel-wrapper');
                if (!wrapper || wrapper._edgeScrollBound) return;
                wrapper._edgeScrollBound = true;

                let rafId = null;
                let scrollDir = 0;

                function ease(t) { return t * t; }

                function scrollStep() {
                    if (scrollDir === 0) { rafId = null; return; }
                    carousel.scrollLeft += scrollDir * MAX_SPEED * ease(Math.abs(scrollDir));
                    rafId = requestAnimationFrame(scrollStep);
                }

                wrapper.addEventListener('mousemove', (e) => {
                    const rect = carousel.getBoundingClientRect();
                    const relX = e.clientX - rect.left;
                    const w = rect.width;

                    let dir = 0;
                    if (relX < ZONE && relX >= 0) {
                        dir = -((ZONE - relX) / ZONE);
                        wrapper.classList.add('scroll-hint-left');
                        wrapper.classList.remove('scroll-hint-right');
                    } else if (relX > w - ZONE && relX <= w) {
                        dir = (relX - (w - ZONE)) / ZONE;
                        wrapper.classList.add('scroll-hint-right');
                        wrapper.classList.remove('scroll-hint-left');
                    } else {
                        wrapper.classList.remove('scroll-hint-left', 'scroll-hint-right');
                    }

                    scrollDir = dir;
                    if (dir !== 0 && !rafId) {
                        carousel.style.scrollSnapType = 'none';
                        rafId = requestAnimationFrame(scrollStep);
                    }
                });

                wrapper.addEventListener('mouseleave', () => {
                    scrollDir = 0;
                    carousel.style.scrollSnapType = '';
                    wrapper.classList.remove('scroll-hint-left', 'scroll-hint-right');
                    if (rafId) { cancelAnimationFrame(rafId); rafId = null; }
                });
            }

            const carousel = document.getElementById('showCarousel');
            if (carousel) attachToCarousel(carousel);
        }

        function cleanupEmptyRows() {
            const tbody = document.getElementById('leadsTableBody');
            if (!tbody) return;
            const rows = Array.from(tbody.querySelectorAll('tr'));
            rows.forEach(row => {
                const editableCells = row.querySelectorAll('[data-field]');
                if (editableCells.length === 0) return;
                const hasContent = Array.from(editableCells).some(cell => {
                    return cell.textContent.trim() !== '';
                });
                // Also consider sumup input contents for blank rows
                const sumupInput = row.querySelector('.sumup-input');
                if (sumupInput && sumupInput.value.trim() !== '') {
                    return;
                }
                if (!hasContent) {
                    row.remove();
                }
            });
        }
    </script>

    <div id="profilePreviewOverlay" class="profile-preview-overlay" aria-hidden="true">
        <div class="profile-preview-modal">
            <div class="profile-preview-header">
                <h3>Lead Registration Preview</h3>
                <button id="profilePreviewClose" type="button" class="profile-preview-close" aria-label="Close preview">✕</button>
            </div>
            <iframe id="profilePreviewIframe" class="profile-preview-iframe" src="about:blank" title="Lead registration preview"></iframe>
        </div>
    </div>

    <div id="commentModalOverlay" class="comment-modal-overlay" hidden>
        <div class="comment-modal" role="dialog" aria-modal="true" aria-labelledby="commentModalTitle">
            <div class="comment-modal-header">
                <h3 id="commentModalTitle">Lead comments</h3>
                <button id="commentModalClose" type="button" class="comment-modal-close" aria-label="Close comments">✕</button>
            </div>
            <textarea id="commentModalInput" placeholder="Read or edit the lead comments here..."></textarea>
            <div class="comment-modal-actions">
                <button id="commentModalCancel" type="button" class="comment-modal-cancel">Cancel</button>
                <button id="commentModalSave" type="button" class="comment-modal-save">Save</button>
            </div>
        </div>
    </div>

<?php if (($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com'): ?>
<!-- CSV Import Modal -->
<div id="csvImportModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9999;align-items:center;justify-content:center;">
    <div style="background:#fff;border-radius:12px;padding:32px;width:480px;max-width:95vw;box-shadow:0 20px 60px rgba(0,0,0,.25);position:relative;">
        <button onclick="document.getElementById('csvImportModal').style.display='none'" style="position:absolute;top:12px;right:16px;background:none;border:none;font-size:20px;cursor:pointer;color:#6b7280;">✕</button>
        <h2 style="margin:0 0 6px;font-size:18px;font-weight:700;color:#111;">📥 Import CSV Leads</h2>
        <p style="margin:0 0 20px;font-size:13px;color:#6b7280;">Upload a CSV file. Rows where both <strong>email</strong> and <strong>interested_in</strong> already exist will be skipped.</p>

        <?php if ($csvImportResult !== null): ?>
        <div style="background:#f0fdf4;border:1px solid #86efac;border-radius:8px;padding:14px;margin-bottom:20px;font-size:13px;">
            <strong style="color:#15803d;">Import complete</strong><br>
            Inserted: <strong><?= $csvImportResult['inserted'] ?></strong> &nbsp;|&nbsp;
            Skipped (duplicates): <strong><?= $csvImportResult['skipped'] ?></strong> &nbsp;|&nbsp;
            Errors: <strong><?= $csvImportResult['errors'] ?></strong>
            <?php if (!empty($csvImportResult['messages'])): ?>
            <details style="margin-top:8px;"><summary style="cursor:pointer;color:#6b7280;">Show details</summary>
                <ul style="margin:6px 0 0;padding-left:16px;color:#374151;">
                    <?php foreach (array_slice($csvImportResult['messages'], 0, 20) as $msg): ?>
                    <li><?= htmlspecialchars($msg) ?></li>
                    <?php endforeach; ?>
                    <?php if (count($csvImportResult['messages']) > 20): ?>
                    <li>…and <?= count($csvImportResult['messages']) - 20 ?> more</li>
                    <?php endif; ?>
                </ul>
            </details>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <form id="csvImportForm" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:16px;">
            <input type="hidden" name="action" value="import_leads_csv">
            <div>
                <label style="display:block;font-size:13px;font-weight:600;color:#374151;margin-bottom:6px;">CSV File</label>
                <input type="file" name="leads_csv" id="csvImportFileInput" accept=".csv" required
                    style="width:100%;padding:8px 10px;border:1px solid #d1d5db;border-radius:8px;font-size:13px;background:#f9fafb;cursor:pointer;box-sizing:border-box;">
            </div>
            <div id="csvImportProgress" style="display:none;align-items:center;gap:10px;padding:10px 14px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;font-size:13px;color:#1d4ed8;">
                <svg style="width:18px;height:18px;flex-shrink:0;animation:csvSpin 0.9s linear infinite;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10" stroke-opacity=".25"/><path d="M12 2a10 10 0 0 1 10 10" stroke-linecap="round"/></svg>
                <span id="csvImportProgressText">Importing…</span>
            </div>
            <div id="csvImportResult" style="display:none;"></div>
            <div style="display:flex;gap:10px;justify-content:flex-end;">
                <button type="button" id="csvImportCancelBtn" onclick="document.getElementById('csvImportModal').style.display='none'"
                    style="padding:9px 18px;border:1px solid #d1d5db;border-radius:8px;background:#fff;font-size:13px;font-weight:600;cursor:pointer;color:#374151;">Cancel</button>
                <button type="submit" id="csvImportSubmitBtn"
                    style="padding:9px 18px;border:none;border-radius:8px;background:#3b82f6;color:#fff;font-size:13px;font-weight:600;cursor:pointer;">Import Leads</button>
            </div>
        </form>
    </div>
</div>
<style>
@keyframes csvSpin {
    to { transform: rotate(360deg); }
}
</style>
<script>
(function () {
    var modal = document.getElementById('csvImportModal');
    var form  = document.getElementById('csvImportForm');
    var submitBtn  = document.getElementById('csvImportSubmitBtn');
    var cancelBtn  = document.getElementById('csvImportCancelBtn');
    var progressEl = document.getElementById('csvImportProgress');
    var progressTxt = document.getElementById('csvImportProgressText');
    var resultEl   = document.getElementById('csvImportResult');

    // Reset modal to its initial state (ready for a new import)
    function resetModal() {
        form.reset();
        progressEl.style.display = 'none';
        resultEl.style.display = 'none';
        resultEl.innerHTML = '';
        submitBtn.disabled = false;
        submitBtn.textContent = 'Import Leads';
        cancelBtn.textContent = 'Cancel';
    }

    // Close and reset
    function closeModal() {
        modal.style.display = 'none';
        resetModal();
    }

    cancelBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        var fileInput = document.getElementById('csvImportFileInput');
        if (!fileInput.files.length) return;

        // Show progress
        submitBtn.disabled = true;
        submitBtn.textContent = 'Importing…';
        progressEl.style.display = 'flex';
        progressTxt.textContent = 'Uploading and processing CSV…';
        resultEl.style.display = 'none';

        var fd = new FormData(form);
        try {
            var resp = await fetch('staff-dashboard.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: fd
            });
            var json = await resp.json();

            progressEl.style.display = 'none';
            submitBtn.disabled = false;
            submitBtn.textContent = 'Import Again';
            cancelBtn.textContent = 'Close';

            var ok = json.errors === 0;
            var bg = ok ? '#f0fdf4' : '#fefce8';
            var border = ok ? '#86efac' : '#fde68a';
            var titleColor = ok ? '#15803d' : '#92400e';
            var title = ok ? 'Import complete' : 'Import finished with errors';

            var msgs = '';
            if (json.messages && json.messages.length) {
                var items = json.messages.map(function(m){ return '<li>' + m.replace(/&/g,'&amp;').replace(/</g,'&lt;') + '</li>'; }).join('');
                msgs = '<details style="margin-top:8px;"><summary style="cursor:pointer;color:#6b7280;">Show details</summary><ul style="margin:6px 0 0;padding-left:16px;color:#374151;">' + items + '</ul></details>';
            }

            resultEl.style.display = 'block';
            resultEl.innerHTML = '<div style="background:' + bg + ';border:1px solid ' + border + ';border-radius:8px;padding:14px;font-size:13px;">'
                + '<strong style="color:' + titleColor + ';">' + title + '</strong><br>'
                + 'Inserted: <strong>' + (json.inserted || 0) + '</strong> &nbsp;|&nbsp;'
                + 'Skipped (duplicates): <strong>' + (json.skipped || 0) + '</strong> &nbsp;|&nbsp;'
                + 'Errors: <strong>' + (json.errors || 0) + '</strong>'
                + msgs
                + '</div>';

            // Refresh leads table in background so new rows appear
            if (json.inserted > 0 && typeof loadDashboardData === 'function') {
                loadDashboardData();
            }
        } catch (err) {
            progressEl.style.display = 'none';
            submitBtn.disabled = false;
            submitBtn.textContent = 'Retry';
            resultEl.style.display = 'block';
            resultEl.innerHTML = '<div style="background:#fef2f2;border:1px solid #fca5a5;border-radius:8px;padding:14px;font-size:13px;color:#991b1b;">'
                + '<strong>Upload failed.</strong> Check your connection and try again.'
                + '</div>';
        }
    });
})();
</script>
<?php endif; ?>

<?php if (($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com'): ?>
<script>
function toggleRevenueDropdown(e) {
    e.stopPropagation();
    const dd = document.getElementById('revenueAccessDropdown');
    dd.style.display = dd.style.display === 'none' ? 'block' : 'none';
}
document.addEventListener('click', () => {
    const dd = document.getElementById('revenueAccessDropdown');
    if (dd) dd.style.display = 'none';
});
document.querySelectorAll('.rev-staff-toggle').forEach(btn => {
    btn.addEventListener('click', async e => {
        e.stopPropagation();
        const uid = btn.dataset.uid;
        const current = btn.dataset.state === '1';
        const thumb = btn.querySelector('span');
        const newState = !current;
        btn.style.background = newState ? '#15803d' : '#d1d5db';
        thumb.style.left = newState ? '18px' : '2px';
        btn.dataset.state = newState ? '1' : '0';
        try {
            const fd = new FormData();
            fd.append('action', 'toggle_revenue_access');
            fd.append('user_id', uid);
            const res = await fetch('staff-dashboard.php', { method: 'POST', body: fd });
            const json = await res.json();
            if (json.status !== 'success') throw new Error();
        } catch {
            btn.style.background = current ? '#15803d' : '#d1d5db';
            thumb.style.left = current ? '18px' : '2px';
            btn.dataset.state = current ? '1' : '0';
        }
    });
});
</script>
<?php endif; ?>

<?php if (($_SESSION['email'] ?? '') === 'admin@b2bgrowthexpo.com'): ?>
<script>
(function() {
    let deleteModeOn = false;

    window.toggleDeleteMode = function() {
        deleteModeOn = !deleteModeOn;
        const btn = document.getElementById('deleteModeBtn');
        const th  = document.getElementById('selectAllTh');
        const allCb = document.getElementById('selectAllCheckbox');

        if (deleteModeOn) {
            btn.classList.add('delete-mode-active');
            btn.title = 'Exit selection mode';
            if (th) th.style.display = '';
            injectRowCheckboxes();
            updateDeleteBar();
        } else {
            btn.classList.remove('delete-mode-active');
            btn.title = 'Select records to delete';
            if (th) th.style.display = 'none';
            if (allCb) allCb.checked = false;
            removeRowCheckboxes();
            hideDeleteBar();
        }
    };

    function injectRowCheckboxes() {
        const rows = document.querySelectorAll('#leadsTableBody tr[data-lead-id]');
        rows.forEach(row => {
            if (row.querySelector('td.select-col')) return;
            const td = document.createElement('td');
            td.className = 'select-col';
            td.innerHTML = '<input type="checkbox" class="lead-select-cb" style="cursor:pointer;width:15px;height:15px;">';
            td.querySelector('input').addEventListener('change', updateDeleteBar);
            row.insertBefore(td, row.firstChild);
        });
    }

    function removeRowCheckboxes() {
        document.querySelectorAll('#leadsTableBody td.select-col').forEach(td => td.remove());
    }

    window.toggleSelectAll = function(checked) {
        document.querySelectorAll('#leadsTableBody .lead-select-cb').forEach(cb => { cb.checked = checked; });
        updateDeleteBar();
    };

    function getSelectedIds() {
        const ids = [];
        document.querySelectorAll('#leadsTableBody tr[data-lead-id]').forEach(row => {
            const cb = row.querySelector('.lead-select-cb');
            if (cb && cb.checked) ids.push(row.dataset.leadId);
        });
        return ids;
    }

    function updateDeleteBar() {
        const ids = getSelectedIds();
        let bar = document.getElementById('deleteActionBar');
        if (!deleteModeOn || ids.length === 0) { if (bar) bar.remove(); return; }
        if (!bar) {
            bar = document.createElement('div');
            bar.id = 'deleteActionBar';
            bar.innerHTML = `
                <span><span class="del-count" id="delCountLabel">${ids.length}</span> record${ids.length === 1 ? '' : 's'} selected</span>
                <button class="del-confirm-btn" onclick="deleteSelectedLeads()">Delete</button>
                <button class="del-cancel-btn" onclick="clearSelection()">Clear</button>
            `;
            document.body.appendChild(bar);
        } else {
            const cl = document.getElementById('delCountLabel');
            if (cl) { cl.textContent = ids.length; cl.nextSibling.textContent = ` record${ids.length === 1 ? '' : 's'} selected`; }
        }
    }

    function hideDeleteBar() {
        const bar = document.getElementById('deleteActionBar');
        if (bar) bar.remove();
    }

    window.clearSelection = function() {
        document.querySelectorAll('#leadsTableBody .lead-select-cb').forEach(cb => { cb.checked = false; });
        const allCb = document.getElementById('selectAllCheckbox');
        if (allCb) allCb.checked = false;
        updateDeleteBar();
    };

    window.deleteSelectedLeads = async function() {
        const ids = getSelectedIds();
        if (!ids.length) return;
        const confirmed = confirm(`Permanently delete ${ids.length} lead${ids.length === 1 ? '' : 's'}? This cannot be undone.`);
        if (!confirmed) return;

        try {
            const fd = new FormData();
            fd.append('action', 'bulk_delete_leads');
            fd.append('lead_ids', JSON.stringify(ids));
            const res  = await fetch('staff-dashboard.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const json = await res.json();
            if (json.status === 'success') {
                // Remove rows from DOM
                ids.forEach(id => {
                    const row = document.querySelector(`#leadsTableBody tr[data-lead-id="${id}"]`);
                    if (row) row.remove();
                });
                const allCb = document.getElementById('selectAllCheckbox');
                if (allCb) allCb.checked = false;
                updateDeleteBar();
                startUndoCountdown('delete');
            } else {
                alert('Delete failed: ' + (json.message || 'Unknown error'));
            }
        } catch (err) {
            alert('Delete request failed. Please try again.');
        }
    };

    let _undoTimer = null;
    let _undoSeconds = 30;

    function startUndoCountdown(type) {
        clearUndoCountdown();
        _undoSeconds = 30;
        const btn = document.getElementById('undoActionBtn');
        if (!btn) return;
        btn.disabled = false;
        btn.title = 'Undo ' + type + ' (' + _undoSeconds + 's)';
        btn.textContent = '↩ ' + _undoSeconds + 's';
        _undoTimer = setInterval(() => {
            _undoSeconds--;
            btn.title = 'Undo ' + type + ' (' + _undoSeconds + 's)';
            btn.textContent = '↩ ' + _undoSeconds + 's';
            if (_undoSeconds <= 0) clearUndoCountdown();
        }, 1000);
    }

    function clearUndoCountdown() {
        if (_undoTimer) { clearInterval(_undoTimer); _undoTimer = null; }
        const btn = document.getElementById('undoActionBtn');
        if (btn) { btn.disabled = true; btn.textContent = '↩'; btn.title = 'Nothing to undo'; }
    }

    window.undoLastAction = async function() {
        clearUndoCountdown();
        try {
            const fd = new FormData();
            fd.append('action', 'undo_last_action');
            const res = await fetch('staff-dashboard.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const json = await res.json();
            if (json.status === 'success') {
                if (typeof loadDashboardData === 'function') loadDashboardData();
                else if (typeof updateDashboardByRole === 'function') updateDashboardByRole();
            } else {
                alert('Undo failed: ' + (json.message || 'Unknown error'));
            }
        } catch (e) {
            alert('Undo request failed.');
        }
    };

    if (typeof _undoAvailableOnLoad !== 'undefined' && _undoAvailableOnLoad) {
        startUndoCountdown(_undoTypeOnLoad);
    }

    // Re-inject checkboxes whenever the table is re-rendered (pagination / filter)
    const tbody = document.getElementById('leadsTableBody');
    if (tbody) {
        new MutationObserver(() => {
            if (!deleteModeOn) return;
            injectRowCheckboxes();
            const allCb = document.getElementById('selectAllCheckbox');
            if (allCb) allCb.checked = false;
            updateDeleteBar();
        }).observe(tbody, { childList: true });
    }
})();
</script>
<?php endif; ?>

<!-- ══════════════════════════════════════════════════════
     USER PROFILE DRAWER
══════════════════════════════════════════════════════ -->
<div id="profileDrawerBackdrop" class="profile-drawer-backdrop" onclick="closeUserProfile()"></div>
<aside id="profileDrawer" class="profile-drawer" aria-label="User Profile">

    <!-- ── Header ── -->
    <div class="profile-drawer-header">
        <div>
            <div class="profile-drawer-title">User Profile</div>
            <span class="profile-drawer-title-sub">Update your personal details</span>
        </div>
        <button class="profile-drawer-close" onclick="closeUserProfile()" title="Close">✕</button>
    </div>

    <!-- ── Photo section ── -->
    <div class="profile-photo-section">
        <div class="profile-photo-ring" id="profilePhotoRing" onclick="document.getElementById('profilePhotoInput').click()">
            <img id="profilePhotoImg" alt="Profile photo">
            <span id="profilePhotoInitials" class="profile-photo-initials">?</span>
            <div class="profile-photo-ring-overlay">📷</div>
        </div>
        <div class="profile-photo-btns">
            <label class="profile-photo-upload-btn" for="profilePhotoInput">📤 Upload Photo</label>
            <input type="file" id="profilePhotoInput" accept="image/jpeg,image/png,image/gif,image/webp" style="display:none" onchange="handleProfilePhotoChange(event)">
            <button class="profile-avatar-pick-btn" onclick="toggleAvatarPicker()">🎭 Avatar</button>
            <button class="profile-photo-remove-btn" id="profilePhotoRemoveBtn" onclick="removeProfilePhoto()">✕ Remove</button>
        </div>
        <p class="profile-photo-hint">JPG, PNG or WEBP · max 3 MB · or pick an animated avatar</p>
    </div>

    <!-- Avatar picker (below photo section) -->
    <div class="profile-avatar-picker" id="profileAvatarPicker">
        <div class="profile-avatar-picker-title">✨ Pick an animated avatar</div>
        <div class="profile-avatar-grid" id="profileAvatarGrid"></div>
    </div>

    <!-- ── Form body ── -->
    <div class="profile-drawer-body">
        <form id="profileForm" onsubmit="return false;">

            <!-- Personal -->
            <div class="profile-section-card">
                <div class="profile-section-label"><span class="profile-section-icon">🧑</span>Personal</div>
                <div class="profile-row profile-row--2col">
                    <div class="profile-field">
                        <label class="profile-label" for="pf_first_name">First Name <span class="profile-hint">(incl. middle)</span></label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">✏️</span>
                            <input class="profile-input" type="text" id="pf_first_name" name="first_name" placeholder="e.g. John Michael" autocomplete="given-name">
                        </div>
                    </div>
                    <div class="profile-field">
                        <label class="profile-label" for="pf_last_name">Last Name</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">✏️</span>
                            <input class="profile-input" type="text" id="pf_last_name" name="last_name" placeholder="e.g. Smith" autocomplete="family-name">
                        </div>
                    </div>
                </div>
                <div class="profile-row" style="margin-top:12px">
                    <div class="profile-field profile-field--half">
                        <label class="profile-label" for="pf_pronouns">Preferred Pronouns</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">🏷️</span>
                            <select class="profile-input" id="pf_pronouns" name="pronouns">
                                <option value="">— Select —</option>
                                <option value="he/him">He / Him</option>
                                <option value="she/her">She / Her</option>
                                <option value="they/them">They / Them</option>
                                <option value="he/they">He / They</option>
                                <option value="she/they">She / They</option>
                                <option value="prefer not to say">Prefer not to say</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Professional -->
            <div class="profile-section-card">
                <div class="profile-section-label"><span class="profile-section-icon">💼</span>Professional</div>
                <div class="profile-row profile-row--2col">
                    <div class="profile-field">
                        <label class="profile-label" for="pf_designation">Job Title</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">🏅</span>
                            <input class="profile-input" type="text" id="pf_designation" name="designation" placeholder="e.g. Sales Manager">
                        </div>
                    </div>
                    <div class="profile-field">
                        <label class="profile-label" for="pf_company_name">Company</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">🏢</span>
                            <input class="profile-input" type="text" id="pf_company_name" name="company_name" placeholder="e.g. Acme Corp">
                        </div>
                    </div>
                </div>
                <div class="profile-row profile-row--2col" style="margin-top:12px">
                    <div class="profile-field">
                        <label class="profile-label" for="pf_manager_name">Manager</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">👤</span>
                            <input class="profile-input" type="text" id="pf_manager_name" name="manager_name" placeholder="e.g. Jane Doe">
                        </div>
                    </div>
                    <div class="profile-field">
                        <label class="profile-label" for="pf_work_location">Work Location</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">📍</span>
                            <input class="profile-input" type="text" id="pf_work_location" name="work_location" placeholder="e.g. London, UK">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Contact -->
            <div class="profile-section-card">
                <div class="profile-section-label"><span class="profile-section-icon">📬</span>Contact</div>
                <div class="profile-row profile-row--2col">
                    <div class="profile-field">
                        <label class="profile-label" for="pf_phone">Phone</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">📞</span>
                            <input class="profile-input" type="tel" id="pf_phone" name="phone" placeholder="+44 7700 900000" autocomplete="tel">
                        </div>
                    </div>
                    <div class="profile-field">
                        <label class="profile-label" for="pf_linkedin_url">LinkedIn</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">🔗</span>
                            <input class="profile-input" type="url" id="pf_linkedin_url" name="linkedin_url" placeholder="linkedin.com/in/…">
                        </div>
                    </div>
                </div>
            </div>

            <!-- About -->
            <div class="profile-section-card">
                <div class="profile-section-label"><span class="profile-section-icon">📝</span>About</div>
                <div class="profile-field">
                    <label class="profile-label" for="pf_bio">Bio / Professional Summary</label>
                    <div class="profile-input-wrap profile-input-wrap--textarea">
                        <span class="profile-input-icon">💬</span>
                        <textarea class="profile-input profile-textarea" id="pf_bio" name="bio" rows="4" maxlength="500"
                            placeholder="Share your experience, expertise and goals…"
                            oninput="document.getElementById('pfBioCounter').textContent=this.value.length+'/500'"></textarea>
                    </div>
                    <div class="profile-bio-counter" id="pfBioCounter">0/500</div>
                </div>
            </div>

        </form>
    </div>

    <div class="profile-drawer-footer">
        <span class="profile-footer-hint">Changes are saved to your account</span>
        <div class="profile-footer-btns">
            <button class="profile-cancel-btn" onclick="closeUserProfile()">Cancel</button>
            <button class="profile-save-btn" id="profileSaveBtn" onclick="saveUserProfile()">Save Changes</button>
        </div>
    </div>
</aside>

<script>
(function () {
    /* ═══════════════════════════════════════════
       ANIMATED AVATARS  (emoji + gradient + animation)
    ═══════════════════════════════════════════ */
    const AVATARS = [
        { id:'av1',  emoji:'🧑',  grad:'#6366f1,#818cf8', anim:'av-anim-float',  label:'Indigo' },
        { id:'av2',  emoji:'👩',  grad:'#f472b6,#fb7185', anim:'av-anim-pulse',  label:'Rose'   },
        { id:'av3',  emoji:'🧔',  grad:'#f59e0b,#fb923c', anim:'av-anim-float',  label:'Amber'  },
        { id:'av4',  emoji:'👩‍🦱', grad:'#a855f7,#c084fc', anim:'av-anim-sway',   label:'Violet' },
        { id:'av5',  emoji:'🦊',  grad:'#ef4444,#f97316', anim:'av-anim-bounce', label:'Fox'    },
        { id:'av6',  emoji:'🐼',  grad:'#64748b,#94a3b8', anim:'av-anim-float',  label:'Panda'  },
        { id:'av7',  emoji:'🤖',  grad:'#0ea5e9,#38bdf8', anim:'av-anim-pulse',  label:'Robot'  },
        { id:'av8',  emoji:'🐱',  grad:'#ec4899,#f9a8d4', anim:'av-anim-sway',   label:'Cat'    },
        { id:'av9',  emoji:'🦁',  grad:'#d97706,#fbbf24', anim:'av-anim-bounce', label:'Lion'   },
        { id:'av10', emoji:'🦋',  grad:'#8b5cf6,#06b6d4', anim:'av-anim-float',  label:'Mystic' },
        { id:'av11', emoji:'🌊',  grad:'#0284c7,#67e8f9', anim:'av-anim-wave',   label:'Ocean'  },
        { id:'av12', emoji:'🌸',  grad:'#be185d,#f9a8d4', anim:'av-anim-pulse',  label:'Blossom'},
        { id:'av13', emoji:'🚀',  grad:'#1d4ed8,#7c3aed', anim:'av-anim-float',  label:'Space'  },
        { id:'av14', emoji:'🐬',  grad:'#0891b2,#22d3ee', anim:'av-anim-sway',   label:'Dolphin'},
        { id:'av15', emoji:'⚡',  grad:'#ca8a04,#fbbf24', anim:'av-anim-pulse',  label:'Spark'  },
        { id:'av16', emoji:'🌙',  grad:'#312e81,#6366f1', anim:'av-anim-float',  label:'Luna'   },
        { id:'av17', emoji:'🦄',  grad:'#9333ea,#ec4899', anim:'av-anim-bounce', label:'Unicorn'},
        { id:'av18', emoji:'🎭',  grad:'#059669,#34d399', anim:'av-anim-sway',   label:'Mask'   },
    ];

    let selectedAvatarId = null;

    // Build avatar grid
    const grid = document.getElementById('profileAvatarGrid');
    if (grid) {
        AVATARS.forEach(av => {
            const el = document.createElement('div');
            el.className = 'av-item';
            el.title = av.label;
            el.dataset.avId = av.id;
            el.style.background = `linear-gradient(135deg,${av.grad})`;
            el.innerHTML = `<span class="${av.anim}" style="font-size:26px;display:flex;align-items:center;justify-content:center;width:100%;height:100%;">${av.emoji}</span>`;
            el.addEventListener('click', () => selectAvatar(av));
            grid.appendChild(el);
        });
    }

    function selectAvatar(av) {
        selectedAvatarId = av.id;
        // Visual selection
        document.querySelectorAll('.av-item').forEach(el => el.classList.remove('selected'));
        const el = document.querySelector(`.av-item[data-av-id="${av.id}"]`);
        if (el) el.classList.add('selected');
        // Show in ring
        applyAvatarToRing(av);
        document.getElementById('profilePhotoRemoveBtn').style.display = 'inline-block';
        // Close picker after short delay
        setTimeout(() => toggleAvatarPicker(false), 320);
    }

    function applyAvatarToRing(av) {
        const img   = document.getElementById('profilePhotoImg');
        const inits = document.getElementById('profilePhotoInitials');
        const ring  = document.getElementById('profilePhotoRing');
        img.style.display   = 'none';
        inits.style.display = 'flex';
        inits.style.fontSize = '38px';
        inits.innerHTML = `<span class="${av.anim}">${av.emoji}</span>`;
        ring.style.background = `linear-gradient(135deg,${av.grad})`;
    }

    window.toggleAvatarPicker = function (forceState) {
        const picker = document.getElementById('profileAvatarPicker');
        const isOpen = typeof forceState === 'boolean' ? !forceState : picker.classList.contains('open');
        picker.classList.toggle('open', !isOpen);
    };

    /* ═══════════════════════════════════════════
       OPEN / CLOSE
    ═══════════════════════════════════════════ */
    window.openUserProfile = function () {
        document.getElementById('userMenuDropdown').classList.remove('open');
        document.getElementById('profileDrawer').classList.add('open');
        document.getElementById('profileDrawerBackdrop').classList.add('open');
        document.body.style.overflow = 'hidden';
        loadUserProfile();
    };
    window.closeUserProfile = function () {
        document.getElementById('profileDrawer').classList.remove('open');
        document.getElementById('profileDrawerBackdrop').classList.remove('open');
        document.body.style.overflow = '';
        document.getElementById('profileAvatarPicker').classList.remove('open');
    };

    /* ═══════════════════════════════════════════
       LOAD
    ═══════════════════════════════════════════ */
    async function loadUserProfile() {
        try {
            const fd = new FormData();
            fd.append('action', 'get_user_profile');
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success' && data.profile) {
                const p = data.profile;
                ['first_name','last_name','company_name','designation','manager_name','phone','work_location','linkedin_url','bio','pronouns'].forEach(f => {
                    const el = document.getElementById('pf_' + f);
                    if (el) el.value = p[f] || '';
                });
                const bio = document.getElementById('pf_bio');
                if (bio) document.getElementById('pfBioCounter').textContent = bio.value.length + '/500';
                const photo = p.profile_photo || '';
                if (photo.startsWith('__avatar__')) {
                    const avId = photo.replace('__avatar__', '');
                    const av   = AVATARS.find(a => a.id === avId);
                    if (av) {
                        selectedAvatarId = avId;
                        applyAvatarToRing(av);
                        // Re-mark selected in grid
                        document.querySelectorAll('.av-item').forEach(el => el.classList.remove('selected'));
                        const avEl = document.querySelector(`.av-item[data-av-id="${avId}"]`);
                        if (avEl) avEl.classList.add('selected');
                        document.getElementById('profilePhotoRemoveBtn').style.display = 'inline-block';
                    }
                } else if (photo) {
                    showUploadedPhoto(photo);
                } else {
                    clearPhotoPreview(p.first_name, p.last_name);
                }
            }
        } catch (e) { console.error(e); }
    }

    function showUploadedPhoto(url) {
        const img  = document.getElementById('profilePhotoImg');
        const init = document.getElementById('profilePhotoInitials');
        const ring = document.getElementById('profilePhotoRing');
        img.src = url; img.style.display = 'block';
        init.style.display = 'none';
        ring.style.background = 'linear-gradient(135deg,#818cf8,#c084fc)';
        document.getElementById('profilePhotoRemoveBtn').style.display = 'inline-block';
        selectedAvatarId = null;
        document.querySelectorAll('.av-item').forEach(el => el.classList.remove('selected'));
    }

    function clearPhotoPreview(first, last) {
        const img  = document.getElementById('profilePhotoImg');
        const init = document.getElementById('profilePhotoInitials');
        const ring = document.getElementById('profilePhotoRing');
        img.style.display = 'none';
        init.style.display = 'flex'; init.style.fontSize = '30px';
        const a = (first||'').trim().charAt(0).toUpperCase();
        const b = (last ||'').trim().charAt(0).toUpperCase();
        init.textContent = (a+b) || '?';
        ring.style.background = 'linear-gradient(135deg,#818cf8,#c084fc)';
        document.getElementById('profilePhotoRemoveBtn').style.display = 'none';
        selectedAvatarId = null;
        document.querySelectorAll('.av-item').forEach(el => el.classList.remove('selected'));
    }

    /* ═══════════════════════════════════════════
       NAVBAR REFLECT  (called after save; page load uses PHP-rendered values)
    ═══════════════════════════════════════════ */
    function refreshNavbar(profileData) {
        const firstName   = (profileData.first_name || '').trim();
        const lastName    = (profileData.last_name  || '').trim();
        const photo       = profileData.profile_photo || '';
        const displayName = [firstName, lastName].filter(Boolean).join(' ') ||
                            (document.getElementById('userMenuBtn')?.dataset.defaultName) || '';

        // Helper: build avatar element
        function makeAv(forNavbar) {
            if (photo.startsWith('__avatar__')) {
                const av = AVATARS.find(a => a.id === photo.replace('__avatar__', ''));
                if (av) {
                    const span = document.createElement('span');
                    span.className = forNavbar ? 'navbar-user-av' : 'navbar-user-av';
                    span.style.background = `linear-gradient(135deg,${av.grad})`;
                    span.style.width = forNavbar ? '26px' : '38px';
                    span.style.height = forNavbar ? '26px' : '38px';
                    span.style.display = 'inline-flex';
                    span.style.alignItems = 'center';
                    span.style.justifyContent = 'center';
                    span.style.borderRadius = '50%';
                    span.style.fontSize = forNavbar ? '15px' : '22px';
                    const inner = document.createElement('span');
                    inner.className = av.anim;
                    inner.textContent = av.emoji;
                    span.appendChild(inner);
                    return span;
                }
            }
            if (photo && !photo.startsWith('__avatar__')) {
                const img = document.createElement('img');
                img.src = photo;
                img.className = 'navbar-user-av navbar-user-av--img';
                if (!forNavbar) { img.style.width='38px'; img.style.height='38px'; img.style.borderRadius='50%'; img.style.objectFit='cover'; }
                return img;
            }
            const sp = document.createElement('span');
            sp.className = 'navbar-user-av';
            sp.textContent = '👤';
            return sp;
        }

        // Navbar button: replace first child (avatar span/img) and update name text
        const btn = document.getElementById('userMenuBtn');
        if (btn) {
            const existing = btn.firstElementChild;
            const newAv = makeAv(true);
            if (existing) btn.replaceChild(newAv, existing);
            else btn.insertBefore(newAv, btn.firstChild);
            const nameEl = document.getElementById('navbarUserNameText');
            if (nameEl && displayName) nameEl.textContent = displayName;
        }

        // Dropdown avatar
        const dropAvatar = document.getElementById('dropdownUserAvatar');
        if (dropAvatar) {
            dropAvatar.innerHTML = '';
            dropAvatar.style.background = '';
            dropAvatar.appendChild(makeAv(false));
        }
        // Dropdown name
        const dropName = document.getElementById('dropdownUserName');
        if (dropName && displayName) dropName.textContent = displayName;
    }

    /* ═══════════════════════════════════════════
       PHOTO UPLOAD
    ═══════════════════════════════════════════ */
    window.handleProfilePhotoChange = async function (e) {
        const file = e.target.files[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = ev => { showUploadedPhoto(ev.target.result); };
        reader.readAsDataURL(file);
        const fd = new FormData();
        fd.append('action', 'upload_profile_photo');
        fd.append('photo', file);
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status !== 'success') showNotification('Upload failed: ' + (data.message||''), 'error');
            else showUploadedPhoto(data.url || '');
        } catch { showNotification('Photo upload error', 'error'); }
    };

    window.removeProfilePhoto = async function () {
        clearPhotoPreview(document.getElementById('pf_first_name').value, document.getElementById('pf_last_name').value);
        document.getElementById('profilePhotoInput').value = '';
        const fd = new FormData();
        fd.append('action', 'save_user_profile');
        fd.append('profile_photo', '');
        try { await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd }); } catch{}
        refreshNavbar({ first_name: document.getElementById('pf_first_name').value, last_name: document.getElementById('pf_last_name').value, profile_photo: '' });
    };

    /* ═══════════════════════════════════════════
       SAVE
    ═══════════════════════════════════════════ */
    window.saveUserProfile = async function () {
        const btn = document.getElementById('profileSaveBtn');
        btn.disabled = true; btn.textContent = 'Saving…';
        const fd = new FormData(document.getElementById('profileForm'));
        fd.append('action', 'save_user_profile');
        if (selectedAvatarId) fd.append('profile_photo', '__avatar__' + selectedAvatarId);
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') {
                showNotification('Profile saved ✓', 'success');
                refreshNavbar({
                    first_name:    document.getElementById('pf_first_name').value,
                    last_name:     document.getElementById('pf_last_name').value,
                    profile_photo: selectedAvatarId ? '__avatar__' + selectedAvatarId
                                   : (document.getElementById('profilePhotoImg').style.display !== 'none'
                                      ? document.getElementById('profilePhotoImg').src : '')
                });
                closeUserProfile();
            } else {
                showNotification('Save failed', 'error');
            }
        } catch { showNotification('Network error', 'error'); }
        btn.disabled = false; btn.textContent = 'Save Changes';
    };
})();
</script>

<!-- ══════════════════════════════════════════════════════
     ACCOUNT SETTINGS DRAWER
══════════════════════════════════════════════════════ -->
<div id="acctDrawerBackdrop" class="profile-drawer-backdrop" onclick="closeAccountSettings()"></div>
<aside id="acctDrawer" class="profile-drawer" aria-label="Account Settings">

    <div class="profile-drawer-header">
        <div>
            <div class="profile-drawer-title">Account Settings</div>
            <span class="profile-drawer-title-sub">Update your login credentials</span>
        </div>
        <button class="profile-drawer-close" onclick="closeAccountSettings()" title="Close">✕</button>
    </div>

    <div class="profile-drawer-body">
        <form id="acctForm" onsubmit="return false;" autocomplete="off">

            <div class="profile-section-card">
                <div class="profile-section-label"><span class="profile-section-icon">📧</span>Email Address</div>
                <div class="profile-field">
                    <label class="profile-label" for="as_email">Login Email</label>
                    <div class="profile-input-wrap">
                        <span class="profile-input-icon">✉️</span>
                        <input class="profile-input" type="email" id="as_email" name="email"
                               autocomplete="off" placeholder="your@email.com">
                    </div>
                </div>
            </div>

            <div class="profile-section-card">
                <div class="profile-section-label"><span class="profile-section-icon">🔒</span>Password</div>
                <div class="profile-field" style="margin-bottom:12px">
                    <label class="profile-label" for="as_password">New Password</label>
                    <div class="profile-input-wrap">
                        <span class="profile-input-icon">🔑</span>
                        <input class="profile-input acct-pw-input" type="password" id="as_password"
                               name="new_password" autocomplete="new-password" placeholder="Enter new password">
                        <button type="button" class="acct-eye-btn" onclick="toggleAcctEye('as_password',this)" tabindex="-1">👁</button>
                    </div>
                </div>
                <div class="profile-field">
                    <label class="profile-label" for="as_confirm">Confirm Password</label>
                    <div class="profile-input-wrap">
                        <span class="profile-input-icon">🔑</span>
                        <input class="profile-input acct-pw-input" type="password" id="as_confirm"
                               name="confirm_password" autocomplete="new-password" placeholder="Re-enter new password">
                        <button type="button" class="acct-eye-btn" onclick="toggleAcctEye('as_confirm',this)" tabindex="-1">👁</button>
                    </div>
                    <div id="acctPwMatchMsg" class="acct-pw-match-msg"></div>
                </div>
                <p class="profile-photo-hint" style="margin-top:10px">Leave blank to keep your current password</p>
            </div>

            <!-- Email Settings -->
            <div class="profile-section-card mail-settings-section">
                <div class="profile-section-label"><span class="profile-section-icon">📨</span>Email Settings (SMTP / IMAP)</div>
                <p class="profile-photo-hint" style="margin-bottom:12px">Configure your personal mailbox to send and receive emails from leads.</p>
                <div class="mail-settings-tabs">
                    <button class="mail-tab-btn active" type="button" onclick="switchMailTab('smtp',this)">📤 Outgoing (SMTP)</button>
                    <button class="mail-tab-btn" type="button" onclick="switchMailTab('imap',this)">📥 Incoming (IMAP)</button>
                </div>
                <!-- SMTP -->
                <div class="mail-tab-pane active" id="mailTabSmtp">
                    <div class="profile-field" style="margin-bottom:10px">
                        <label class="profile-label">Mail Server Host</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">🖥️</span>
                            <input class="profile-input" type="text" id="ms_smtp_host" placeholder="e.g. mail.b2bgrowthexpo.com">
                        </div>
                    </div>
                    <div style="display:flex;gap:10px;margin-bottom:10px">
                        <div class="profile-field" style="flex:1;margin:0">
                            <label class="profile-label">Port</label>
                            <div class="profile-input-wrap">
                                <input class="profile-input" type="number" id="ms_smtp_port" value="465" style="padding-left:12px">
                            </div>
                        </div>
                        <div class="profile-field" style="flex:1;margin:0">
                            <label class="profile-label">Encryption</label>
                            <div class="profile-input-wrap">
                                <select class="profile-input" id="ms_smtp_enc" style="padding-left:12px;appearance:auto">
                                    <option value="ssl">SSL (port 465)</option>
                                    <option value="tls">TLS (port 587)</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="profile-field" style="margin-bottom:10px">
                        <label class="profile-label">Username (your email)</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">✉️</span>
                            <input class="profile-input" type="email" id="ms_smtp_username" placeholder="you@b2bgrowthexpo.com">
                        </div>
                    </div>
                    <div class="profile-field">
                        <label class="profile-label">Password</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">🔑</span>
                            <input class="profile-input" type="password" id="ms_smtp_password" autocomplete="new-password" placeholder="Leave blank to keep existing">
                        </div>
                    </div>
                </div>
                <!-- IMAP -->
                <div class="mail-tab-pane" id="mailTabImap">
                    <div class="profile-field" style="margin-bottom:10px">
                        <label class="profile-label">IMAP Server Host</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">🖥️</span>
                            <input class="profile-input" type="text" id="ms_imap_host" placeholder="e.g. mail.b2bgrowthexpo.com">
                        </div>
                    </div>
                    <div style="display:flex;gap:10px;margin-bottom:10px">
                        <div class="profile-field" style="flex:1;margin:0">
                            <label class="profile-label">Port</label>
                            <div class="profile-input-wrap">
                                <input class="profile-input" type="number" id="ms_imap_port" value="993" style="padding-left:12px">
                            </div>
                        </div>
                        <div class="profile-field" style="flex:1;margin:0">
                            <label class="profile-label">Folder</label>
                            <div class="profile-input-wrap">
                                <input class="profile-input" type="text" id="ms_imap_folder" value="INBOX" style="padding-left:12px">
                            </div>
                        </div>
                    </div>
                    <div class="profile-field" style="margin-bottom:10px">
                        <label class="profile-label">Username (your email)</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">✉️</span>
                            <input class="profile-input" type="email" id="ms_imap_username" placeholder="you@b2bgrowthexpo.com">
                        </div>
                    </div>
                    <div class="profile-field">
                        <label class="profile-label">Password</label>
                        <div class="profile-input-wrap">
                            <span class="profile-input-icon">🔑</span>
                            <input class="profile-input" type="password" id="ms_imap_password" autocomplete="new-password" placeholder="Leave blank to keep existing">
                        </div>
                    </div>
                </div>
                <button type="button" class="profile-save-btn" style="margin-top:14px;width:100%" onclick="saveMailSettings()">Save Email Settings</button>
            </div>

            <!-- Email Signature -->
            <div class="profile-section-card">
                <div class="profile-section-label"><span class="profile-section-icon">✍️</span>Email Signature</div>
                <p class="profile-photo-hint" style="margin-bottom:10px">Automatically appended to new emails you compose.</p>
                <div class="msgr-rich-toolbar" style="margin-bottom:6px;border-radius:6px;border:1px solid #e5e7eb">
                    <button type="button" title="Bold"          onclick="document.getElementById('emailSigEditor').focus();document.execCommand('bold')"><b>B</b></button>
                    <button type="button" title="Italic"        onclick="document.getElementById('emailSigEditor').focus();document.execCommand('italic')"><i>I</i></button>
                    <button type="button" title="Underline"     onclick="document.getElementById('emailSigEditor').focus();document.execCommand('underline')"><u>U</u></button>
                    <span class="msgr-tb-sep"></span>
                    <button type="button" title="Clear formatting" onclick="document.getElementById('emailSigEditor').focus();document.execCommand('removeFormat')">⊘</button>
                </div>
                <div id="emailSigEditor" contenteditable="true"
                     style="min-height:80px;max-height:200px;overflow-y:auto;padding:10px 12px;border:1px solid #e5e7eb;border-radius:6px;font-size:13px;line-height:1.6;color:#374151;outline:none;background:#fff"
                     spellcheck="true"></div>
                <button type="button" class="profile-save-btn" style="margin-top:10px;width:100%" onclick="saveEmailSignature()">Save Signature</button>
            </div>

        </form>
    </div>

    <div class="profile-drawer-footer">
        <span class="profile-footer-hint">Changes apply on next login</span>
        <div class="profile-footer-btns">
            <button class="profile-cancel-btn" onclick="closeAccountSettings()">Cancel</button>
            <button class="profile-save-btn" id="acctSaveBtn" onclick="saveAccountSettings()">Save Changes</button>
        </div>
    </div>
</aside>

<style>
.acct-pw-input { padding-right: 38px; }
.acct-eye-btn {
    position: absolute; right: 10px; top: 50%; transform: translateY(-50%);
    background: none; border: none; cursor: pointer; font-size: 14px;
    padding: 2px 4px; color: #9ca3af; transition: color .15s; line-height: 1;
}
.acct-eye-btn:hover { color: #6366f1; }
.acct-pw-match-msg {
    font-size: 11.5px; margin-top: 4px; min-height: 16px;
    transition: color .2s;
}
.acct-pw-match-msg.ok  { color: #16a34a; }
.acct-pw-match-msg.err { color: #dc2626; }
</style>

<script>
(function () {
    window.closeAccountSettings = function () {
        document.getElementById('acctDrawer').classList.remove('open');
        document.getElementById('acctDrawerBackdrop').classList.remove('open');
        document.body.style.overflow = '';
    };

    window.toggleAcctEye = function (inputId, btn) {
        const inp = document.getElementById(inputId);
        if (!inp) return;
        const show = inp.type === 'password';
        inp.type = show ? 'text' : 'password';
        btn.textContent = show ? '🙈' : '👁';
    };

    async function loadAccountSettings() {
        const fd = new FormData();
        fd.append('action', 'get_account_settings');
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') {
                document.getElementById('as_email').value    = data.email    || '';
                document.getElementById('as_password').value = data.password || '';
                document.getElementById('as_confirm').value  = data.password || '';
                document.getElementById('acctPwMatchMsg').textContent = '';
                document.getElementById('acctPwMatchMsg').className   = 'acct-pw-match-msg';
            }
        } catch (e) { console.error(e); }
    }
    window.loadAccountSettings = loadAccountSettings;

    // Live match indicator
    ['as_password','as_confirm'].forEach(id => {
        document.getElementById(id)?.addEventListener('input', checkMatch);
    });
    function checkMatch() {
        const pw  = document.getElementById('as_password').value;
        const cfm = document.getElementById('as_confirm').value;
        const msg = document.getElementById('acctPwMatchMsg');
        if (!cfm) { msg.textContent = ''; msg.className = 'acct-pw-match-msg'; return; }
        if (pw === cfm) { msg.textContent = '✓ Passwords match'; msg.className = 'acct-pw-match-msg ok'; }
        else            { msg.textContent = '✗ Passwords do not match'; msg.className = 'acct-pw-match-msg err'; }
    }

    window.saveAccountSettings = async function () {
        const pw  = document.getElementById('as_password').value;
        const cfm = document.getElementById('as_confirm').value;
        if (pw !== cfm) {
            showNotification('Passwords do not match', 'error');
            return;
        }
        const btn = document.getElementById('acctSaveBtn');
        btn.disabled = true; btn.textContent = 'Saving…';
        const fd = new FormData();
        fd.append('action', 'save_account_settings');
        fd.append('email',        document.getElementById('as_email').value.trim());
        fd.append('new_password', pw);
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') {
                showNotification('Account updated ✓', 'success');
                closeAccountSettings();
            } else {
                showNotification(data.message || 'Save failed', 'error');
            }
        } catch { showNotification('Network error', 'error'); }
        btn.disabled = false; btn.textContent = 'Save Changes';
    };

    // ── Mail settings tab switcher ────────────────────────────────────────
    window.switchMailTab = function(tab, el) {
        document.querySelectorAll('.mail-tab-btn').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.mail-tab-pane').forEach(p => p.classList.remove('active'));
        el.classList.add('active');
        document.getElementById(tab === 'smtp' ? 'mailTabSmtp' : 'mailTabImap').classList.add('active');
    };

    // ── Load mail settings into the form ─────────────────────────────────
    async function loadMailSettings() {
        try {
            const fd = new FormData();
            fd.append('action', 'load_user_smtp_imap');
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success' && data.settings) {
                const s = data.settings;
                document.getElementById('ms_smtp_host').value     = s.smtp_host     || '';
                document.getElementById('ms_smtp_port').value     = s.smtp_port     || 465;
                document.getElementById('ms_smtp_enc').value      = s.smtp_encryption || 'ssl';
                document.getElementById('ms_smtp_username').value = s.smtp_username || '';
                document.getElementById('ms_smtp_password').value = s.smtp_password || '';
                document.getElementById('ms_imap_host').value     = s.imap_host     || '';
                document.getElementById('ms_imap_port').value     = s.imap_port     || 993;
                document.getElementById('ms_imap_folder').value   = s.imap_folder   || 'INBOX';
                document.getElementById('ms_imap_username').value = s.imap_username || '';
                document.getElementById('ms_imap_password').value = s.imap_password || '';
            }
        } catch {}
    }

    // Extend loadAccountSettings to also load mail settings and signature
    const _origLoadAcct = window.loadAccountSettings;
    window.loadAccountSettings = async function() {
        if (_origLoadAcct) {
            const fd = new FormData();
            fd.append('action', 'get_account_settings');
            try {
                const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
                const data = await res.json();
                if (data.status === 'success') {
                    document.getElementById('as_email').value    = data.email    || '';
                    document.getElementById('as_password').value = data.password || '';
                    document.getElementById('as_confirm').value  = data.password || '';
                    document.getElementById('acctPwMatchMsg').textContent = '';
                    document.getElementById('acctPwMatchMsg').className   = 'acct-pw-match-msg';
                    const sigEditor = document.getElementById('emailSigEditor');
                    if (sigEditor) sigEditor.innerHTML = data.signature || '';
                }
            } catch (e) { console.error(e); }
        }
        await loadMailSettings();
    };

    // ── Save mail settings ────────────────────────────────────────────────
    window.saveMailSettings = async function() {
        const btn = event.target;
        btn.disabled = true; btn.textContent = 'Saving…';
        const fd = new FormData();
        fd.append('action',            'save_user_smtp_imap');
        fd.append('smtp_host',         document.getElementById('ms_smtp_host').value.trim());
        fd.append('smtp_port',         document.getElementById('ms_smtp_port').value);
        fd.append('smtp_encryption',   document.getElementById('ms_smtp_enc').value);
        fd.append('smtp_username',     document.getElementById('ms_smtp_username').value.trim());
        fd.append('smtp_password',     document.getElementById('ms_smtp_password').value);
        fd.append('imap_host',         document.getElementById('ms_imap_host').value.trim());
        fd.append('imap_port',         document.getElementById('ms_imap_port').value);
        fd.append('imap_folder',       document.getElementById('ms_imap_folder').value.trim() || 'INBOX');
        fd.append('imap_username',     document.getElementById('ms_imap_username').value.trim());
        fd.append('imap_password',     document.getElementById('ms_imap_password').value);
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') {
                if (data.syncing) {
                    showNotification('Email settings saved. Syncing your inbox — emails will appear shortly.', 'success');
                } else {
                    showNotification('Email settings saved', 'success');
                }
                // Clear password fields after save
                document.getElementById('ms_smtp_password').value = '';
                document.getElementById('ms_imap_password').value = '';
            } else {
                showNotification(data.message || 'Save failed', 'error');
            }
        } catch { showNotification('Network error', 'error'); }
        btn.disabled = false; btn.textContent = 'Save Email Settings';
    };

    // ── Save email signature ──────────────────────────────────────────────
    window.saveEmailSignature = async function() {
        const btn = event.target;
        btn.disabled = true; btn.textContent = 'Saving…';
        const sig = document.getElementById('emailSigEditor').innerHTML.trim();
        const fd  = new FormData();
        fd.append('action',    'save_email_signature');
        fd.append('signature', sig);
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') {
                window.emailSignature = sig;
                showNotification('Signature saved ✓', 'success');
            } else {
                showNotification('Save failed', 'error');
            }
        } catch { showNotification('Network error', 'error'); }
        btn.disabled = false; btn.textContent = 'Save Signature';
    };
})();
</script>

<script>
// ── Notification Bell ─────────────────────────────────────────────────────
(function() {
    let notifPanelOpen = false;
    let notifPollTimer = null;

    window.toggleNotifPanel = function(e) {
        e.stopPropagation();
        notifPanelOpen = !notifPanelOpen;
        document.getElementById('notifPanel').classList.toggle('open', notifPanelOpen);
        if (notifPanelOpen) fetchNotifications();
    };

    document.addEventListener('click', function(e) {
        const wrap = document.getElementById('notifBellWrap');
        if (wrap && !wrap.contains(e.target)) {
            notifPanelOpen = false;
            document.getElementById('notifPanel').classList.remove('open');
        }
    });

    async function fetchNotifications(silent) {
        try {
            const fd = new FormData();
            fd.append('action', 'fetch_notifications');
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status !== 'success') return;

            // Update badge
            const badge = document.getElementById('notifBadge');
            const count = parseInt(data.unread_count || 0);
            badge.textContent = count > 99 ? '99+' : count;
            badge.setAttribute('data-count', count);

            if (notifPanelOpen) renderNotifPanel(data.notifications || [], data.pending_requests || []);
        } catch {}
    }

    function renderNotifPanel(notifications, pendingRequests) {
        const list = document.getElementById('notifList');
        if (!notifications.length && !pendingRequests.length) {
            list.innerHTML = '<div class="notif-empty">No notifications yet</div>';
            return;
        }

        const typeIcon = {
            reassignment_request:  '🔄',
            reassignment_approved: '✅',
            reassignment_denied:   '❌',
            reassignment_admin:    '⚙️',
            email_reply:           '📧',
        };

        // Pending requests (approve/deny actions) first
        const reqHtml = pendingRequests.map(r => {
            const ln = (r.lead_name || '').trim() || r.lead_email;
            const co = r.company_name ? ` · ${escNotif(r.company_name)}` : '';
            return `<div class="notif-item unread" data-request-id="${r.request_id}">
                <div class="notif-item-title">🔄 Reassignment Request</div>
                <div class="notif-item-body">${escNotif(r.to_user_name)} wants to take lead: <strong>${escNotif(ln)}</strong>${co}</div>
                <div class="notif-request-actions">
                    <button class="notif-approve-btn" onclick="respondReassignment(${r.request_id},'approve',this)">✓ Approve</button>
                    <button class="notif-deny-btn"    onclick="respondReassignment(${r.request_id},'deny',this)">✕ Deny</button>
                </div>
                <div class="notif-item-time">${formatNotifTime(r.requested_at)}</div>
            </div>`;
        }).join('');

        const notifHtml = notifications.map(n => {
            const icon = typeIcon[n.type] || '🔔';
            return `<div class="notif-item ${n.is_read == 1 ? '' : 'unread'}">
                <input type="checkbox" class="notif-cb" data-id="${n.notification_id}"
                       onclick="event.stopPropagation()" onchange="onNotifCbChange()">
                <div class="notif-item-content" onclick="markNotifRead(${n.notification_id}, this.closest('.notif-item'))">
                    <div class="notif-item-title">${icon} ${escNotif(n.title)}</div>
                    <div class="notif-item-body">${escNotif(n.body)}</div>
                    <div class="notif-item-time">${formatNotifTime(n.created_at)}</div>
                </div>
            </div>`;
        }).join('');

        list.innerHTML = reqHtml + notifHtml;
    }

    window.respondReassignment = async function(requestId, response, btn) {
        btn.closest('.notif-request-actions').querySelectorAll('button').forEach(b => b.disabled = true);
        try {
            const fd = new FormData();
            fd.append('action', 'respond_to_reassignment');
            fd.append('request_id', requestId);
            fd.append('response', response);
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') {
                showNotification(response === 'approve' ? 'Lead reassigned successfully' : 'Request denied', 'success');
                fetchNotifications();
                // Refresh leads table if visible
                if (typeof loadLeads === 'function') loadLeads();
            } else {
                showNotification(data.message || 'Error', 'error');
            }
        } catch { showNotification('Network error', 'error'); }
    };

    window.markNotifRead = async function(notifId, el) {
        el.classList.remove('unread');
        try {
            const fd = new FormData();
            fd.append('action', 'mark_notification_read');
            fd.append('notification_id', notifId);
            await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            fetchNotifications(true);
        } catch {}
    };

    window.markAllNotificationsRead = async function() {
        try {
            const fd = new FormData();
            fd.append('action', 'mark_notification_read');
            await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            fetchNotifications();
        } catch {}
    };

    window.onNotifCbChange = function() {
        const anyChecked = !!document.querySelector('#notifList .notif-cb:checked');
        const btn = document.getElementById('notifClearSelectedBtn');
        if (btn) { btn.disabled = !anyChecked; btn.style.opacity = anyChecked ? '1' : '0.4'; }
    };

    window.clearSelectedNotifications = async function() {
        const checked = Array.from(document.querySelectorAll('#notifList .notif-cb:checked'));
        if (!checked.length) return;
        const ids = checked.map(cb => cb.dataset.id);
        if (!confirm(`Remove ${ids.length} selected notification${ids.length > 1 ? 's' : ''}?`)) return;
        try {
            const fd = new FormData();
            fd.append('action', 'clear_notifications');
            fd.append('which', 'selected');
            fd.append('ids', JSON.stringify(ids));
            await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            fetchNotifications();
        } catch {}
    };

    window.clearNotifications = async function(which) {
        try {
            const fd = new FormData();
            fd.append('action', 'clear_notifications');
            fd.append('which', which);
            await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            fetchNotifications();
        } catch {}
    };

    function escNotif(s) {
        return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function formatNotifTime(ts) {
        if (!ts) return '';
        const d = new Date(ts.replace(' ','T'));
        const now = new Date();
        const diffMs = now - d;
        const diffMins = Math.floor(diffMs / 60000);
        if (diffMins < 1)  return 'Just now';
        if (diffMins < 60) return diffMins + 'm ago';
        const diffHrs = Math.floor(diffMins / 60);
        if (diffHrs < 24)  return diffHrs + 'h ago';
        return d.toLocaleDateString([], {month:'short', day:'numeric'});
    }

    // Poll every 30 seconds
    fetchNotifications();
    notifPollTimer = setInterval(fetchNotifications, 30000);
})();
</script>

<script>
// ── FAB Unread Message Badge + Sound ─────────────────────────────────────
(function() {
    const fabBadge = document.getElementById('messengerFabBadge');
    let prevTotal = 0;
    window.getFabUnreadTotal = function() { return prevTotal; };

    // Soft two-tone chime using Web Audio API (no external file needed)
    function playMsgSound() {
        try {
            const ctx  = new (window.AudioContext || window.webkitAudioContext)();
            function tone(freq, startT, dur) {
                const osc  = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.type = 'sine';
                osc.frequency.setValueAtTime(freq, startT);
                gain.gain.setValueAtTime(0.22, startT);
                gain.gain.exponentialRampToValueAtTime(0.001, startT + dur);
                osc.start(startT);
                osc.stop(startT + dur);
            }
            tone(880, ctx.currentTime,        0.18);
            tone(660, ctx.currentTime + 0.18, 0.22);
        } catch {}
    }

    function updateFabBadge(total) {
        const badge = document.getElementById('messengerFabBadge');
        if (!badge) return;
        if (total > 0) {
            badge.textContent = total > 99 ? '99+' : total;
            badge.style.transform = 'translateZ(0) scale(1)';
            badge.style.opacity   = '1';
        } else {
            badge.style.transform = 'translateZ(0) scale(0)';
            badge.style.opacity   = '0';
        }
    }

    window.clearFabBadge = async function() {
        prevTotal = 0;
        updateFabBadge(0);
        try {
            const fd = new FormData();
            fd.append('action', 'mark_messages_read');
            await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
        } catch {}
    };

    let _fabPollActive = false;
    async function pollFabUnread() {
        if (_fabPollActive) return;          // skip if a request is already in-flight
        _fabPollActive = true;
        try {
            const fd = new FormData();
            fd.append('action', 'fetch_fab_unread');
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status !== 'success') return;
            const total = parseInt(data.total || 0);
            const isNew = total > prevTotal;
            prevTotal = total;
            // Update badge and play chime in the same synchronous block so they
            // are committed to the DOM and audio hardware at the exact same moment.
            updateFabBadge(total);
            if (isNew) {
                playMsgSound();
                // If the panel is already open, switch to Inbox immediately so the new
                // email is visible without waiting for the slower 30-second IMAP poll.
                const panelOpen = document.getElementById('msgrPanel')?.classList.contains('open');
                if (panelOpen && typeof window.msgrSetFolder === 'function') {
                    window.msgrSetFolder('inbox');
                }
            }
        } catch {}
        finally { _fabPollActive = false; }
    }

    // Mark a specific lead's messages as read, then re-poll badge
    window.markLeadMessagesRead = async function(leadEmail) {
        if (typeof window.clearLeadUnreadBadge === 'function') window.clearLeadUnreadBadge(leadEmail);
        try {
            const fd = new FormData();
            fd.append('action', 'mark_messages_read');
            fd.append('lead_email', leadEmail);
            await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            await pollFabUnread();
        } catch {}
    };

    async function pollImapAndRefresh() {
        const fd = new FormData();
        fd.append('action', 'poll_imap');
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            const n = data.imported || 0;
            if (n > 0) {
                // Switch the messenger to Inbox so the reply is immediately visible
                if (typeof window.msgrSetFolder === 'function') window.msgrSetFolder('inbox');
                else if (typeof window.triggerMessengerRefresh === 'function') window.triggerMessengerRefresh();
            }
        } catch {}
        // No separate pollFabUnread here — the dedicated 4-second interval below
        // already keeps the badge in sync without waiting for the slow IMAP fetch.
    }

    // Poll badge every 4 seconds (fast, lightweight DB query).
    // IMAP check stays on its own slower cadence — badge no longer depends on it.
    pollFabUnread();
    setInterval(pollFabUnread, 4000);
    setTimeout(pollImapAndRefresh, 5000);
    setInterval(pollImapAndRefresh, 30000);
})();
</script>

<script>
// ── Assigned-to dropdown: intercept reassignment requests ─────────────────
(function() {
    // Track prevValue on focus (more reliable than mouseover)
    document.addEventListener('focusin', function(e) {
        const t = e.target;
        if (t.classList && t.classList.contains('assigned-to-dropdown')) {
            t.dataset.prevValue = t.value;
        }
    }, true);

    function revertDropdown(select) {
        const prev = select.dataset.prevValue;
        if (prev !== undefined) {
            for (let i = 0; i < select.options.length; i++) {
                if (select.options[i].value === prev) { select.selectedIndex = i; break; }
            }
        }
    }

    document.addEventListener('change', async function(e) {
        const target = e.target;
        if (!target.classList.contains('assigned-to-dropdown')) return;
        const row = target.closest('tr');
        if (!row) return;

        // Stop the generic tbody save handler — we handle this ourselves
        e.stopImmediatePropagation();

        const email    = row.dataset.email;
        const newValue = target.value;
        const oldValue = target.dataset.prevValue ?? newValue;

        // No actual change (e.g. user picked the same value)
        if (newValue === oldValue) return;

        // Build a confirmation message based on context.
        // The page exposes the current user's display name via a data attribute or meta tag if available.
        // Fallback: just ask generically.
        const currentUser = (document.querySelector('meta[name="crm-user-name"]') || {}).content || '';
        const currentRole = (document.querySelector('meta[name="crm-user-role"]') || {}).content || '';
        const isAdmin     = currentRole === 'admin';
        const isSelfAssign = newValue === currentUser;

        let confirmMsg;
        if (isAdmin) {
            confirmMsg = `You are about to change assignment from "${oldValue}" to "${newValue}".\n\nDo you wish to proceed?`;
        } else if (isSelfAssign) {
            confirmMsg = oldValue && oldValue !== 'Unassigned'
                ? `This lead currently belongs to "${oldValue}".\n\nA request will be sent to them for approval. Proceed?`
                : `Assign this lead to yourself?`;
        } else if (oldValue && oldValue !== 'Unassigned' && oldValue !== currentUser) {
            confirmMsg = `You are about to request a change of assignment from "${oldValue}" to "${newValue}".\n\nDo you wish to proceed?`;
        } else {
            confirmMsg = `You are about to reassign your lead to "${newValue}".\n\nDo you wish to proceed?`;
        }

        if (!confirm(confirmMsg)) {
            revertDropdown(target);
            return;
        }

        const fd = new FormData();
        fd.append('action', 'save_lead_field');
        fd.append('email',  email);
        fd.append('field',  'assigned_to');
        fd.append('value',  newValue);
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') {
                target.dataset.prevValue = newValue;
                showNotification('Assignment updated', 'success');
            } else if (data.status === 'pending') {
                revertDropdown(target); // dropdown stays on old value until the request resolves
                showNotification(data.message || 'Request sent', 'success');
            } else {
                revertDropdown(target);
                showNotification(data.message || 'Update failed', 'error');
            }
        } catch {
            revertDropdown(target);
            showNotification('Network error', 'error');
        }
    }, true); // capture phase so we beat the generic tbody handler
})();
</script>

<!-- ═══════════════════════════════════════════════════════════════════════════
     MESSENGER FAB + PANEL
     ═══════════════════════════════════════════════════════════════════════════ -->

<!-- FAB trigger button -->
<button id="messengerFab" title="Open Messenger" aria-label="Messenger">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
    </svg>
    <span id="messengerFabBadge" class="fab-badge">0</span>
</button>

<!-- Backdrop -->
<div id="messengerBackdrop" class="msgr-backdrop" onclick="closeMessenger()"></div>

<!-- Messenger Panel -->
<div id="messengerPanel" class="msgr-panel" role="dialog" aria-modal="true" aria-label="Lead Messenger">

    <!-- Edge/corner resize handles (outside the panel via negative offsets) -->
    <div class="msgr-rs msgr-rs-n"  id="msgrRsN"></div>
    <div class="msgr-rs msgr-rs-w"  id="msgrRsW"></div>
    <div class="msgr-rs msgr-rs-e"  id="msgrRsE"></div>
    <div class="msgr-rs msgr-rs-nw" id="msgrRsNw"></div>
    <div class="msgr-rs msgr-rs-ne" id="msgrRsNe"></div>

    <!-- Note popup — lives outside .msgr-inner so overflow:hidden doesn't clip it -->
    <div id="msgrNotePopup" class="msgr-note-popup" style="display:none" role="dialog" aria-label="Notes">
        <div class="msgr-note-popup-header">
            <span>📝 Notes — <span id="msgrNoteLeadName"></span></span>
            <button class="msgr-note-popup-close" onclick="closeNotePopup()" title="Close">✕</button>
        </div>
        <div id="msgrNoteList" class="msgr-note-list">
            <div class="msgr-note-empty">No notes yet.</div>
        </div>
        <div class="msgr-note-compose">
            <textarea id="msgrNoteText" class="msgr-note-popup-textarea" placeholder="Add a note…" rows="3"></textarea>
            <div class="msgr-note-popup-footer">
                <button class="msgr-note-cancel-btn" onclick="closeNotePopup()">Cancel</button>
                <button class="msgr-note-save-btn"   onclick="saveNote()">Save note</button>
            </div>
        </div>
    </div>

    <!-- Inner wrapper clips content to rounded corners (panel is overflow:visible for handles) -->
    <div class="msgr-inner">

    <!-- Panel header -->
    <div class="msgr-header">
        <div class="msgr-header-left">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="20" height="20" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
            <span>Messenger</span>
        </div>
        <button class="msgr-close-btn" onclick="closeMessenger()" title="Close">&#x2715;</button>
    </div>

    <!-- Body: sidebar + conversation -->
    <div class="msgr-body">

        <!-- Leads sidebar / Inbox -->
        <aside class="msgr-sidebar">
            <div class="msgr-search-wrap" style="display:flex;align-items:center;gap:6px">
                <input type="search" id="msgrSearch" class="msgr-search" placeholder="Search contacts…" oninput="filterLeadsList(this.value)" autocomplete="off" style="flex:1;min-width:0">
                <button class="msgr-new-msg-btn" onclick="openFreeCompose('email')" title="New Email">
                    📧
                </button>
                <button class="msgr-new-msg-btn" onclick="openFreeCompose('whatsapp')" title="New WhatsApp" style="font-size:13px;padding:0 6px">
                    💬
                </button>
                <button class="msgr-new-msg-btn" onclick="openFreeCompose('sms')" title="New SMS" style="font-size:13px;padding:0 6px">
                    📱
                </button>
                <button class="msgr-pane-max-btn" id="msgrSidebarMaxBtn" onclick="msgrTogglePaneFocus('sidebar')" title="Expand contacts pane">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="13" height="13"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
                </button>
            </div>
            <div class="msgr-inbox-bar">
                <select id="msgrFolderSel" class="msgr-inbox-sel" onchange="msgrSetFolder(this.value)">
                    <option value="inbox">Inbox</option>
                    <option value="sent">Sent</option>
                    <option value="draft">Drafts</option>
                    <option value="bin">Bin</option>
                </select>
                <select id="msgrStatusSel" class="msgr-inbox-sel" onchange="msgrSetStatus(this.value)">
                    <option value="all">All</option>
                    <option value="unread">Unread</option>
                </select>
            </div>
            <button id="msgrEmptyBinBtn" class="msgr-empty-bin-btn" style="display:none" onclick="msgrEmptyBin()">Empty Bin</button>
            <ul id="msgrLeadList" class="msgr-lead-list">
                <li class="msgr-list-placeholder">Loading…</li>
            </ul>
        </aside>

        <!-- Horizontal split handle (drag to resize sidebar width) -->
        <div id="msgrHResize" class="msgr-h-resize" title="Drag to resize"></div>

        <!-- Conversation pane -->
        <section class="msgr-conv">
            <!-- Conversation header (shown when a lead is selected) -->
            <div class="msgr-conv-header" id="msgrConvHeader" style="display:none">
                <div class="msgr-conv-avatar" id="msgrConvAvatar">?</div>
                <div class="msgr-conv-meta">
                    <div class="msgr-conv-name" id="msgrConvName">—</div>
                    <div class="msgr-conv-sub" id="msgrConvSub">—</div>
                </div>
                <div class="msgr-conv-actions">
                    <button id="msgrRefreshBtn" type="button" class="msgr-refresh-btn" title="Refresh conversation" onclick="msgrManualRefresh()">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" width="16" height="16"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.5"/></svg>
                    </button>
                    <button class="msgr-pane-max-btn" id="msgrThreadMaxBtn" onclick="msgrTogglePaneFocus('thread')" title="Expand conversation">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="13" height="13"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
                    </button>
                </div>
            </div>

            <!-- Empty state -->
            <div class="msgr-empty-state" id="msgrEmptyState">
                <svg viewBox="0 0 24 24" fill="none" stroke="#ccc" stroke-width="1.5" width="64" height="64" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                <p>Select a lead to start a conversation</p>
            </div>

            <!-- Messages thread -->
            <div class="msgr-thread" id="msgrThread" style="display:none"></div>

            <!-- Vertical split handle (drag to resize thread vs composer) -->
            <div id="msgrVResize" class="msgr-v-resize" title="Drag to resize"></div>

            <!-- Composer -->
            <div class="msgr-composer" id="msgrComposer" style="display:none">

                <!-- Channel tabs -->
                <div class="msgr-ch-tabs">
                    <button class="msgr-ch-tab active" data-ch="email"    onclick="switchMsgrChannel('email',this)">📧 Email</button>
                    <button class="msgr-ch-tab"         data-ch="whatsapp" onclick="switchMsgrChannel('whatsapp',this)">💬 WhatsApp</button>
                    <button class="msgr-ch-tab"         data-ch="sms"      onclick="switchMsgrChannel('sms',this)">📱 SMS</button>
                    <button id="msgrNoteBtn" class="msgr-ch-tab" style="margin-left:auto" onclick="openNotePopup()" title="Add a note for this lead">📝 Note</button>
                    <button class="msgr-pane-max-btn" id="msgrComposerMaxBtn" onclick="msgrTogglePaneFocus('composer')" title="Expand composer" style="margin-left:4px">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="13" height="13"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
                    </button>
                </div>

                <!-- Email-only header fields -->
                <div id="msgrEmailFields" class="msgr-email-fields">
                    <div class="msgr-ef-row" style="align-items:flex-start;padding-top:5px;padding-bottom:5px">
                        <span class="msgr-ef-lbl" style="padding-top:3px">To</span>
                        <div id="msgrToChips" class="msgr-chip-wrap">
                            <input type="text" id="msgrToInput" class="msgr-chip-input" placeholder="Add recipient…"
                                   onkeydown="msgrChipKeydown(event,'msgrToChips','msgrToInput')"
                                   onblur="msgrChipBlur(event,'msgrToChips','msgrToInput')">
                        </div>
                        <button type="button" class="msgr-ccbcc-btn" style="flex-shrink:0;margin-top:1px" onclick="toggleMsgrCcBcc()">CC / BCC</button>
                    </div>
                    <div class="msgr-ef-row" id="msgrCcRow" style="display:none">
                        <span class="msgr-ef-lbl">CC</span>
                        <input type="text" id="msgrCcField" class="msgr-ef-input" placeholder="cc1@example.com, cc2@example.com">
                    </div>
                    <div class="msgr-ef-row" id="msgrBccRow" style="display:none">
                        <span class="msgr-ef-lbl">BCC</span>
                        <input type="text" id="msgrBccField" class="msgr-ef-input" placeholder="bcc@example.com">
                    </div>
                    <div class="msgr-ef-row">
                        <span class="msgr-ef-lbl">Subject</span>
                        <input type="text" id="msgrSubject" class="msgr-ef-input" placeholder="Email subject…">
                    </div>
                </div>

                <!-- Rich-text toolbar (email only) -->
                <div id="msgrRichToolbar" class="msgr-rich-toolbar">
                    <button type="button" title="Bold"          onclick="execFmt('bold')"><b>B</b></button>
                    <button type="button" title="Italic"        onclick="execFmt('italic')"><i>I</i></button>
                    <button type="button" title="Underline"     onclick="execFmt('underline')"><u>U</u></button>
                    <button type="button" title="Strikethrough" onclick="execFmt('strikeThrough')"><s>S</s></button>
                    <span class="msgr-tb-sep"></span>
                    <button type="button" title="Bullet list"   onclick="execFmt('insertUnorderedList')">•≡</button>
                    <button type="button" title="Numbered list" onclick="execFmt('insertOrderedList')">1≡</button>
                    <button type="button" title="Block quote"   onclick="execFmt('formatBlock','blockquote')">❝</button>
                    <span class="msgr-tb-sep"></span>
                    <button type="button" title="Clear formatting" onclick="execFmt('removeFormat')">⊘</button>
                </div>

                <!-- Body: contenteditable for email, textarea for others -->
                <div id="msgrRichBody" class="msgr-rich-body" contenteditable="true" spellcheck="true" data-placeholder="Compose your email…"></div>
                <textarea id="msgrInput" class="msgr-textarea" placeholder="Type a message… (Ctrl+Enter to send)" rows="3" oninput="onMsgrInput()" onkeydown="handleComposerKey(event)" style="display:none"></textarea>

                <!-- Phone field: shown for whatsapp/sms -->
                <div id="msgrPhoneRow" class="msgr-phone-row" style="display:none;align-items:flex-start;padding-top:5px;padding-bottom:5px">
                    <span class="msgr-ef-lbl" style="padding-top:3px">Phone</span>
                    <div id="msgrPhoneChips" class="msgr-chip-wrap">
                        <input type="text" id="msgrPhoneInput" class="msgr-chip-input" placeholder="Add number…"
                               onkeydown="msgrChipKeydown(event,'msgrPhoneChips','msgrPhoneInput')"
                               onblur="msgrChipBlur(event,'msgrPhoneChips','msgrPhoneInput')">
                    </div>
                </div>

                <!-- Attachment chips + bottom action bar -->
                <div class="msgr-bottom-bar">
                    <div id="msgrAttachChips" class="msgr-attach-chips"></div>
                    <div class="msgr-bottom-actions">
                        <label class="msgr-icon-btn" id="msgrAttachLabel" title="Attach file (max 10 MB)" style="position:relative;overflow:hidden;">
                            📎
                            <input type="file" id="msgrFileInput" multiple
                                   style="position:absolute;inset:0;opacity:0;width:100%;height:100%;cursor:pointer;"
                                   onchange="handleFileAttach(event)"
                                   accept=".jpg,.jpeg,.png,.gif,.webp,.mp4,.mov,.avi,.mkv,.webm,.3gp,.mp3,.ogg,.wav,.m4a,.pdf,.doc,.docx,.xls,.xlsx,.txt,.zip">
                        </label>
                        <span id="msgrSmsCount" class="msgr-sms-count" style="display:none">0 / 160</span>
                        <button class="msgr-send-btn" onclick="sendMessage()" title="Send (Ctrl+Enter)">
                            <svg viewBox="0 0 24 24" fill="currentColor" width="18" height="18"><path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"/></svg>
                        </button>
                    </div>
                </div>
            </div>
        </section>
    </div>

    </div><!-- /.msgr-inner -->
</div>

<style>
/* ── FAB ──────────────────────────────────────────────────────────────────── */
#messengerFab {
    position: fixed;
    z-index: 9000;
    width: 58px;
    height: 58px;
    border-radius: 50%;
    /* translucent glass */
    background: rgba(13, 110, 253, 0.38);
    backdrop-filter: blur(18px) saturate(180%);
    -webkit-backdrop-filter: blur(18px) saturate(180%);
    border: 1.5px solid rgba(255,255,255,0.28);
    color: #fff;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 4px 20px rgba(13,110,253,0.22), inset 0 1px 0 rgba(255,255,255,0.22);
    /* scale-only transition — position managed by JS */
    transition: box-shadow 0.2s ease, opacity 0.2s ease;
    touch-action: none;
    user-select: none;
    -webkit-user-select: none;
}
#messengerFab.dragging { cursor: move; opacity: 0.88; box-shadow: 0 8px 32px rgba(13,110,253,0.5); }
#messengerFab:not(.dragging):hover { box-shadow: 0 6px 28px rgba(13,110,253,0.55), inset 0 1px 0 rgba(255,255,255,0.25); }
#messengerFab svg { width: 26px; height: 26px; pointer-events: none; }
.fab-badge {
    position: absolute;
    top: 4px; left: 4px;
    min-width: 22px; height: 22px;
    background: #22c55e;
    color: #fff;
    font-size: 12px;
    font-weight: 700;
    border-radius: 11px;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 4px;
    border: 2px solid rgba(255,255,255,0.7);
    pointer-events: none;
    /* Own GPU compositing layer — changes paint independently from the
       parent FAB's backdrop-filter blur, so badge appears the instant
       JS fires rather than waiting for the blur re-composite. */
    transform: translateZ(0) scale(0);
    opacity: 0;
    will-change: transform, opacity;
}
/* Pointed tip toward the docked wall, via ::after triangle */
#messengerFab.docked-right::after,
#messengerFab.docked-left::after {
    content: '';
    position: absolute;
    top: 50%;
    transform: translateY(-50%);
    width: 0; height: 0;
    pointer-events: none;
}
/* Right wall: tip points right */
#messengerFab.docked-right::after {
    right: -8px;
    border-top: 8px solid transparent;
    border-bottom: 8px solid transparent;
    border-left: 8px solid rgba(13, 110, 253, 0.38);
}
/* Left wall: tip points left */
#messengerFab.docked-left::after {
    left: -8px;
    border-top: 8px solid transparent;
    border-bottom: 8px solid transparent;
    border-right: 8px solid rgba(13, 110, 253, 0.38);
}

/* ── Dark theme: purple FAB + panel ──────────────────────────────────────── */
body.theme-dark #messengerFab {
    background: rgba(139, 92, 246, 0.48);
    box-shadow: 0 4px 20px rgba(139,92,246,0.32), inset 0 1px 0 rgba(255,255,255,0.14);
}
body.theme-dark #messengerFab:not(.dragging):hover {
    box-shadow: 0 6px 28px rgba(139,92,246,0.62), inset 0 1px 0 rgba(255,255,255,0.22);
}
body.theme-dark #messengerFab.dragging {
    box-shadow: 0 8px 32px rgba(139,92,246,0.58);
}
body.theme-dark #messengerFab.docked-right::after {
    border-left-color: rgba(139, 92, 246, 0.48);
}
body.theme-dark #messengerFab.docked-left::after {
    border-right-color: rgba(139, 92, 246, 0.48);
}
body.theme-dark .msgr-header {
    background: rgba(109, 40, 217, 0.58);
}

/* ── Warm theme: amber FAB + panel ──────────────────────────────────────── */
body.theme-warm #messengerFab {
    background: rgba(245, 158, 11, 0.48);
    box-shadow: 0 4px 20px rgba(245,158,11,0.28), inset 0 1px 0 rgba(255,255,255,0.18);
}
body.theme-warm #messengerFab:not(.dragging):hover {
    box-shadow: 0 6px 28px rgba(245,158,11,0.58), inset 0 1px 0 rgba(255,255,255,0.25);
}
body.theme-warm #messengerFab.dragging {
    box-shadow: 0 8px 32px rgba(245,158,11,0.52);
}
body.theme-warm #messengerFab.docked-right::after {
    border-left-color: rgba(245, 158, 11, 0.48);
}
body.theme-warm #messengerFab.docked-left::after {
    border-right-color: rgba(245, 158, 11, 0.48);
}
body.theme-warm .msgr-header {
    background: rgba(217, 119, 6, 0.58);
}

/* ── Backdrop ─────────────────────────────────────────────────────────────── */
.msgr-backdrop {
    position: fixed;
    inset: 0;
    z-index: 9001;
    background: rgba(0,0,0,0.22);
    backdrop-filter: blur(2px);
    -webkit-backdrop-filter: blur(2px);
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.25s ease;
}
.msgr-backdrop.open { opacity: 1; pointer-events: all; }

/* ── Panel (glass) ────────────────────────────────────────────────────────── */
.msgr-panel {
    position: fixed;
    bottom: 0;
    z-index: 9002;
    width: min(860px, 96vw);
    height: min(620px, 92vh);
    background: rgba(255, 255, 255, 0.82);
    border: 1px solid rgba(0,0,0,0.08);
    border-radius: 18px;
    box-shadow: 0 8px 32px rgba(0,0,0,0.12), 0 -6px 24px rgba(0,0,0,0.09), 0 0 0 1px rgba(0,0,0,0.07);
    display: flex;
    flex-direction: column;
    transform: translateY(110%);
    transition: transform 0.32s cubic-bezier(0.34,1.18,0.64,1), left 0s, right 0s, bottom 0s;
    overflow: visible; /* handles extend outside; content clipped by .msgr-inner */
}
.msgr-inner {
    position: absolute; inset: 0;
    overflow: hidden;
    border-radius: inherit;
    display: flex; flex-direction: column;
}
.msgr-panel.open { transform: translateY(0); }
/* Panel anchors — toggled by JS based on FAB side */
.msgr-panel.panel-right { right: 0; left: auto; }
.msgr-panel.panel-left  { left: 0; right: auto; }

/* ── Header (glass tint) ──────────────────────────────────────────────────── */
.msgr-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 18px;
    background: rgba(13, 110, 253, 0.52);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
    border-bottom: 1px solid rgba(255,255,255,0.18);
    color: #fff;
    flex-shrink: 0;
}
.msgr-header-left { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 15px; }
.msgr-close-btn {
    background: none; border: none; color: #fff; font-size: 18px;
    cursor: pointer; opacity: 0.85; padding: 2px 6px; border-radius: 4px;
    transition: opacity 0.15s, background 0.15s;
    position: relative; z-index: 25;
}
.msgr-close-btn:hover { opacity: 1; background: rgba(255,255,255,0.2); }

/* ── Body layout ──────────────────────────────────────────────────────────── */
.msgr-body {
    display: flex;
    flex: 1;
    min-height: 0;
    overflow: hidden;
}

/* ── Sidebar (glass) ──────────────────────────────────────────────────────── */
.msgr-sidebar {
    width: 270px;
    min-width: 220px;
    flex-shrink: 0;
    border-right: 1px solid rgba(255,255,255,0.4);
    display: flex;
    flex-direction: column;
    overflow: hidden;
    background: rgba(248, 250, 252, 0.22);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
}
.msgr-search-wrap { padding: 10px 12px; border-bottom: 1px solid rgba(0,0,0,0.07); }
.msgr-search {
    width: 100%; padding: 8px 12px;
    border: 1px solid rgba(0,0,0,0.12);
    border-radius: 8px; font-size: 13px; outline: none;
    background: rgba(255,255,255,0.7);
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    color: #111;
    transition: border-color 0.15s, background 0.15s;
}
.msgr-search:focus { border-color: #0d6efd; background: rgba(255,255,255,0.9); }
.msgr-search-wrap .msgr-new-msg-btn,
.msgr-search-wrap .msgr-pane-max-btn {
    transition: opacity 0.2s, max-width 0.25s, padding 0.2s, margin 0.2s;
    overflow: hidden; max-width: 40px;
}
.msgr-search-wrap.search-active .msgr-new-msg-btn,
.msgr-search-wrap.search-active .msgr-pane-max-btn {
    opacity: 0; max-width: 0; padding: 0 !important; margin: 0 !important; pointer-events: none;
}
.msgr-lead-list {
    list-style: none; margin: 0; padding: 0;
    overflow-y: auto; flex: 1;
}
.msgr-lead-item {
    padding: 12px 14px;
    cursor: pointer;
    border-bottom: 1px solid rgba(0,0,0,0.05);
    transition: background 0.15s;
    display: flex;
    gap: 10px;
    align-items: flex-start;
}
.msgr-lead-item:hover { background: rgba(239,246,255,0.8); }
.msgr-lead-item.active { background: rgba(219,234,254,0.9); border-left: 3px solid #0d6efd; }
.msgr-lead-avatar {
    width: 38px; height: 38px; border-radius: 50%;
    background: rgba(13,110,253,0.85); color: #fff;
    display: flex; align-items: center; justify-content: center;
    font-weight: 700; font-size: 14px; flex-shrink: 0;
}
.msgr-lead-info { min-width: 0; flex: 1; }
.msgr-lead-name { font-weight: 600; font-size: 13px; color: #111; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; gap: 6px; }
.msgr-lead-preview { font-size: 11.5px; color: #6b7280; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 2px; }
.msgr-unread-badge { flex-shrink: 0; min-width: 18px; height: 18px; background: #22c55e; color: #fff; font-size: 10px; font-weight: 700; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center; padding: 0 4px; }
.msgr-lead-item.has-unread .msgr-lead-preview { color: #111; font-weight: 600; }
.msgr-lead-draft  { font-size: 11px; color: #0d6efd; font-style: italic; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; line-height: 1.4; }
.msgr-list-placeholder { padding: 20px 16px; color: #9ca3af; font-size: 13px; text-align: center; }

/* ── Inbox controls inside messenger sidebar ─────────────────────────────── */
.msgr-new-msg-btn {
    flex-shrink: 0; width: 30px; height: 30px;
    border: 1px solid rgba(0,0,0,0.12); border-radius: 8px;
    background: rgba(255,255,255,0.7); color: #0d6efd;
    display: flex; align-items: center; justify-content: center;
    cursor: pointer; transition: background 0.15s, border-color 0.15s;
}
.msgr-new-msg-btn:hover { background: #eff6ff; border-color: #0d6efd; }
.msgr-inbox-bar { display: flex; gap: 6px; padding: 6px 10px 4px; }
.msgr-inbox-sel {
    flex: 1; min-width: 0;
    border: 1px solid rgba(0,0,0,0.12); border-radius: 7px;
    padding: 5px 7px; font-size: 12px; color: #374151;
    background: rgba(255,255,255,0.75); cursor: pointer; outline: none;
}
.msgr-inbox-sel:focus { border-color: #0d6efd; }
.msgr-empty-bin-btn {
    display: block; width: calc(100% - 20px); margin: 0 10px 4px;
    padding: 5px 0; background: rgba(254,242,242,0.9); color: #dc2626;
    border: 1px solid #fca5a5; border-radius: 7px;
    font-size: 11.5px; font-weight: 600; cursor: pointer;
}
.msgr-empty-bin-btn:hover { background: #fee2e2; }
.msgr-thread-top-row { display: flex; align-items: baseline; justify-content: space-between; gap: 4px; }
.msgr-thread-time { font-size: 10.5px; color: #9ca3af; flex-shrink: 0; font-variant-numeric: tabular-nums; }
.msgr-thread-subj { font-size: 11.5px; color: #4b5563; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin: 1px 0 1px; }
.msgr-lead-item:not(.read) .msgr-thread-subj { color: #111; font-weight: 500; }
.msgr-thread-del {
    display: none; flex-shrink: 0; align-self: center;
    background: none; border: none; padding: 4px; border-radius: 5px;
    color: #9ca3af; cursor: pointer; line-height: 1;
}
.msgr-lead-item:hover .msgr-thread-del { display: block; }
.msgr-thread-del:hover { color: #dc2626; background: rgba(254,242,242,0.85); }
.msgr-thread-restore {
    display: none; flex-shrink: 0; align-self: center;
    background: none; border: none; padding: 4px; border-radius: 5px;
    color: #9ca3af; cursor: pointer; line-height: 1;
}
.msgr-lead-item:hover .msgr-thread-restore { display: block; }
.msgr-thread-restore:hover { color: #16a34a; background: rgba(240,253,244,0.85); }

/* ── Conversation pane ────────────────────────────────────────────────────── */
.msgr-conv {
    flex: 1;
    display: flex;
    flex-direction: column;
    min-width: 0;
    overflow: hidden;
    background: rgba(240, 244, 248, 0.20);
    backdrop-filter: blur(24px);
    -webkit-backdrop-filter: blur(24px);
}

/* ── Conv header ──────────────────────────────────────────────────────────── */
.msgr-conv-header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    background: rgba(255,255,255,0.30);
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    border-bottom: 1px solid rgba(255,255,255,0.25);
    flex-shrink: 0;
}
.msgr-conv-avatar {
    width: 40px; height: 40px; border-radius: 50%;
    background: rgba(13,110,253,0.85); color: #fff;
    display: flex; align-items: center; justify-content: center;
    font-weight: 700; font-size: 16px; flex-shrink: 0;
}
.msgr-conv-meta { flex: 1; min-width: 0; }
.msgr-conv-name { font-weight: 700; font-size: 14px; color: #111; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.msgr-conv-sub  { font-size: 12px; color: #6b7280; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.msgr-conv-actions { display: flex; gap: 8px; }
.msgr-refresh-btn {
    display: flex; align-items: center; justify-content: center;
    width: 32px; height: 32px; border-radius: 50%;
    background: none; border: 1.5px solid #e5e7eb; color: #6b7280;
    cursor: pointer; transition: color 0.15s, border-color 0.15s, transform 0.3s;
}
.msgr-refresh-btn:hover { color: #111; border-color: #9ca3af; }
.msgr-refresh-btn.spinning svg { animation: msgrSpin 0.6s linear; }
@keyframes msgrSpin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }

/* ── Empty state ──────────────────────────────────────────────────────────── */
.msgr-empty-state {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 14px;
    color: #9ca3af;
    font-size: 14px;
    padding: 20px;
}

/* ── Thread ───────────────────────────────────────────────────────────────── */
.msgr-thread {
    flex: 1;
    overflow-y: auto;
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 10px;
    scroll-behavior: smooth;
}
.msgr-bubble-wrap {
    display: flex;
    flex-direction: column;
    max-width: 72%;
    position: relative;
}
.msgr-msg-actions {
    display: none;
    flex-direction: row;
    gap: 1px;
    margin-top: 4px;
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    padding: 2px;
    box-shadow: 0 1px 5px rgba(0,0,0,0.09);
}
.msgr-bubble-wrap:hover .msgr-msg-actions { display: flex; }
.msgr-bubble-wrap.sent     .msgr-msg-actions { align-self: flex-end; }
.msgr-bubble-wrap.received .msgr-msg-actions { align-self: flex-start; }
.msgr-msg-action-btn {
    display: inline-flex; align-items: center; justify-content: center;
    width: 28px; height: 28px;
    background: transparent; border: none; border-radius: 6px;
    color: #6b7280; cursor: pointer;
    transition: background 0.1s, color 0.1s;
}
.msgr-msg-action-btn:hover { background: #eff6ff; color: #0d6efd; }
.msgr-msg-action-btn svg { pointer-events: none; }
.msgr-quote-toggle {
    cursor: pointer; border: none; background: none; padding: 0;
    font-size: 12px; color: #9ca3af; margin: 4px 0; display: block;
}
.msgr-quote-toggle:hover { color: #0d6efd; }
.msgr-quoted-block {
    border-left: 3px solid #cbd5e1; padding: 4px 10px;
    color: #64748b; font-size: 12.5px; margin-top: 4px;
}
.msgr-bubble-wrap.sent { align-self: flex-end; align-items: flex-end; }
.msgr-bubble-wrap.received { align-self: flex-start; align-items: flex-start; }
.msgr-bubble {
    padding: 9px 14px;
    border-radius: 18px;
    font-size: 13.5px;
    line-height: 1.5;
    word-wrap: break-word;
    white-space: pre-wrap;
    max-width: 100%;
    position: relative;
}
.sent .msgr-bubble {
    background: #dbeafe;
    color: #1e3a5f;
    border-radius: 18px 0 18px 18px;
    box-shadow: 0 1px 6px rgba(59,130,246,0.12);
    margin-right: 12px;
}
.msgr-bubble-wrap.sent::before {
    content: '';
    position: absolute;
    top: 0;
    right: 0;
    width: 0;
    height: 0;
    border-left: 12px solid #dbeafe;
    border-bottom: 14px solid transparent;
}
.received .msgr-bubble {
    background: #dcfce7;
    color: #14532d;
    border-radius: 0 18px 18px 18px;
    box-shadow: 0 1px 6px rgba(34,197,94,0.12);
    margin-left: 12px;
}
.msgr-bubble-wrap.received::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    width: 0;
    height: 0;
    border-right: 12px solid #dcfce7;
    border-bottom: 14px solid transparent;
}
.msgr-bubble-meta {
    font-size: 10.5px;
    color: #9ca3af;
    margin-top: 3px;
    padding: 0 2px;
}
.msgr-status-icon { font-size: 10px; margin-left: 5px; vertical-align: middle; }
.msgr-status-icon.sent     { color: #9ca3af; }
.msgr-status-icon.delivered{ color: #22c55e; }
.msgr-status-icon.failed   { color: #ef4444; font-weight: bold; }
.msgr-status-icon.logonly  { color: #d1d5db; }
.msgr-status-icon.pending  { color: #9ca3af; }
.msgr-channel-pill {
    display: inline-block;
    font-size: 10px;
    font-weight: 600;
    padding: 1px 6px;
    border-radius: 99px;
    margin-right: 4px;
    text-transform: uppercase;
    letter-spacing: 0.3px;
}
.pill-whatsapp { background: rgba(209,250,229,0.9); color: #065f46; }
.pill-sms      { background: rgba(219,234,254,0.9); color: #1e40af; }
.pill-email    { background: rgba(254,243,199,0.9); color: #92400e; }
.pill-note     { background: rgba(243,244,246,0.9); color: #374151; }
.msgr-thread-empty {
    flex: 1; display: flex; flex-direction: column;
    align-items: center; justify-content: center;
    gap: 8px; color: #9ca3af; font-size: 13px; padding: 30px;
}

/* ── Composer (glass) ─────────────────────────────────────────────────────── */
.msgr-composer {
    background: rgba(255,255,255,0.28);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
    border-top: 1px solid rgba(255,255,255,0.28);
    padding: 0;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
}
/* Channel tabs */
.msgr-ch-tabs {
    display: flex; align-items: center; gap: 2px;
    padding: 6px 10px 0; border-bottom: 1px solid rgba(0,0,0,0.08);
    flex-wrap: wrap;
    position: relative; /* anchor for the note popup */
}
.msgr-ch-tab {
    padding: 5px 10px; font-size: 11.5px; font-weight: 500;
    border: none; border-radius: 6px 6px 0 0; background: transparent;
    color: #6b7280; cursor: pointer; transition: background 0.12s, color 0.12s;
}
.msgr-ch-tab:hover { background: rgba(0,0,0,0.05); }
.msgr-ch-tab.active { background: rgba(13,110,253,0.1); color: #0d6efd; font-weight: 700; }

/* Note popup — positioned as absolute child of #messengerPanel (via JS) */
.msgr-note-popup {
    position: absolute;
    width: 320px;
    background: rgba(255,255,255,0.97);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
    border: 1px solid rgba(0,0,0,0.13);
    border-radius: 12px;
    box-shadow: 0 8px 32px rgba(0,0,0,0.16), 0 2px 8px rgba(0,0,0,0.08);
    z-index: 9010; /* above panel (9002) and inner content */
    overflow: hidden;
    display: flex; flex-direction: column;
    animation: notePopIn 0.16s ease;
}
@keyframes notePopIn {
    from { opacity: 0; transform: translateY(6px) scale(0.97); }
    to   { opacity: 1; transform: translateY(0)   scale(1); }
}
.msgr-note-popup-header {
    display: flex; align-items: center; justify-content: space-between;
    padding: 10px 14px;
    background: rgba(254,243,199,0.75);
    border-bottom: 1px solid rgba(0,0,0,0.07);
    font-size: 12.5px; font-weight: 600; color: #92400e;
    flex-shrink: 0;
}
.msgr-note-popup-header > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.msgr-note-popup-close {
    background: none; border: none; cursor: pointer;
    color: #9ca3af; font-size: 13px; padding: 0 0 0 8px; flex-shrink: 0;
    transition: color 0.12s;
}
.msgr-note-popup-close:hover { color: #374151; }

/* Scrollable past-notes list */
.msgr-note-list {
    flex: 1; overflow-y: auto; padding: 8px 12px;
    display: flex; flex-direction: column; gap: 7px;
    max-height: 200px; min-height: 44px;
}
.msgr-note-empty { color: #9ca3af; font-size: 12px; text-align: center; padding: 10px 0; }
.msgr-note-item {
    background: rgba(254,243,199,0.45);
    border: 1px solid rgba(251,191,36,0.22);
    border-radius: 8px; padding: 7px 10px;
}
.msgr-note-item-body { font-size: 12.5px; color: #1f2937; white-space: pre-wrap; word-break: break-word; }
.msgr-note-item-meta { font-size: 11px; color: #9ca3af; margin-top: 3px; }

/* Chip / tag input (email To + phone) */
.msgr-chip-wrap {
    flex: 1; min-width: 0; display: flex; flex-wrap: wrap; align-items: center; gap: 3px;
    min-height: 24px;
}
.msgr-chip {
    display: inline-flex; align-items: center; gap: 2px;
    background: #e8f0fe; color: #1a56db; border-radius: 4px;
    padding: 1px 4px 1px 7px; font-size: 12px; line-height: 1.7; max-width: 220px;
}
.msgr-chip > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.msgr-chip-x {
    background: none; border: none; padding: 0 1px; cursor: pointer; line-height: 1;
    color: #5a6ea0; font-size: 14px; flex-shrink: 0;
}
.msgr-chip-x:hover { color: #c0392b; }
.msgr-chip-input {
    border: none; background: transparent; outline: none;
    font-size: 12.5px; color: #1e293b; flex: 1; min-width: 80px; padding: 1px 0;
}
.msgr-chip-input::placeholder { color: #bbb; }
/* Phone row (whatsapp/sms, below composer) */
.msgr-phone-row {
    display: flex; align-items: center; gap: 8px; flex-shrink: 0;
    padding: 4px 12px; border-top: 1px solid rgba(0,0,0,0.06);
}

/* Compose area */
.msgr-note-compose { border-top: 1px solid rgba(0,0,0,0.07); flex-shrink: 0; }
.msgr-note-popup-textarea {
    display: block; width: 100%; box-sizing: border-box;
    padding: 9px 14px; border: none; resize: none;
    font-size: 13px; line-height: 1.5; color: #1f2937;
    background: transparent; outline: none; font-family: inherit;
}
.msgr-note-popup-footer {
    display: flex; justify-content: flex-end; gap: 8px;
    padding: 7px 12px;
    border-top: 1px solid rgba(0,0,0,0.07);
    background: rgba(249,250,251,0.6);
}
.msgr-note-cancel-btn {
    padding: 5px 12px; font-size: 12px; border-radius: 6px;
    border: 1px solid rgba(0,0,0,0.12); background: transparent; color: #6b7280;
    cursor: pointer; transition: background 0.12s;
}
.msgr-note-cancel-btn:hover { background: rgba(0,0,0,0.04); }
.msgr-note-save-btn {
    padding: 5px 14px; font-size: 12px; font-weight: 600; border-radius: 6px;
    border: none; background: rgba(251,191,36,0.9); color: #78350f;
    cursor: pointer; transition: background 0.12s;
}
.msgr-note-save-btn:hover    { background: #fbbf24; }
.msgr-note-save-btn:disabled { opacity: 0.6; cursor: default; }
/* Email fields */
.msgr-email-fields { border-bottom: 1px solid rgba(0,0,0,0.07); }
.msgr-ef-row {
    display: flex; align-items: center; gap: 6px;
    border-bottom: 1px solid rgba(0,0,0,0.05); padding: 4px 12px;
}
.msgr-ef-row:last-child { border-bottom: none; }
.msgr-ef-lbl { font-size: 11px; font-weight: 600; color: #9ca3af; min-width: 50px; }
.msgr-ef-input {
    flex: 1; border: none; background: transparent;
    font-size: 12.5px; color: #1e293b; outline: none; padding: 2px 0;
}
.msgr-ccbcc-btn {
    font-size: 10.5px; color: #9ca3af; border: none; background: none;
    cursor: pointer; padding: 2px 7px; border-radius: 4px; white-space: nowrap;
}
.msgr-ccbcc-btn:hover { background: rgba(0,0,0,0.06); color: #374151; }
/* Rich-text toolbar */
.msgr-rich-toolbar {
    display: flex; align-items: center; gap: 1px;
    padding: 4px 10px; border-bottom: 1px solid rgba(0,0,0,0.07); flex-wrap: wrap;
}
.msgr-rich-toolbar button {
    width: 28px; height: 26px; border: none; border-radius: 4px;
    background: transparent; cursor: pointer; font-size: 12.5px;
    color: #374151; display: flex; align-items: center; justify-content: center;
    transition: background 0.1s;
}
.msgr-rich-toolbar button:hover { background: rgba(0,0,0,0.09); }
.msgr-tb-sep { width: 1px; height: 16px; background: rgba(0,0,0,0.1); margin: 0 3px; flex-shrink:0; }
/* Rich body */
.msgr-rich-body {
    min-height: 80px; max-height: 160px; overflow-y: auto;
    padding: 9px 13px; font-size: 13.5px; line-height: 1.55;
    color: #1e293b; outline: none; word-wrap: break-word;
}
.msgr-rich-body:empty::before {
    content: attr(data-placeholder); color: #9ca3af; pointer-events: none;
}
.msgr-rich-body a { color: #0d6efd; }
.msgr-rich-body blockquote {
    border-left: 3px solid #cbd5e1; margin: 4px 0 4px 6px;
    padding: 2px 8px; color: #475569;
}
/* Bottom bar */
.msgr-bottom-bar {
    display: flex; flex-direction: column; gap: 3px; padding: 6px 12px 0;
}
.msgr-attach-chips { display: flex; flex-wrap: wrap; gap: 4px; }
.msgr-attach-chip {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 3px 8px; background: rgba(226,232,240,0.85);
    border-radius: 99px; font-size: 11px; color: #374151; max-width: 200px;
}
.msgr-attach-chip .chip-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 130px; }
.msgr-attach-chip button { border: none; background: none; cursor: pointer; color: #9ca3af; font-size: 13px; padding: 0 1px; line-height: 1; }
.msgr-attach-chip button:hover { color: #ef4444; }
.msgr-attach-chip.uploading { opacity: 0.55; }
.msgr-bottom-actions { display: flex; align-items: center; justify-content: flex-end; gap: 6px; }
.msgr-icon-btn {
    width: 32px; height: 32px; border-radius: 6px; border: none;
    background: transparent; cursor: pointer; font-size: 18px;
    display: flex; align-items: center; justify-content: center;
    transition: background 0.1s;
}
.msgr-icon-btn:hover { background: rgba(0,0,0,0.07); }
.msgr-sms-count { font-size: 11px; color: #9ca3af; }
.msgr-sms-count.warn { color: #f59e0b; }
.msgr-sms-count.over { color: #ef4444; font-weight: 700; }
/* Thread additions */
.msgr-bubble-wrap.email { max-width: 88%; }
.msgr-day-sep {
    display: flex; align-items: center; gap: 10px;
    color: #9ca3af; font-size: 10.5px; font-weight: 600; text-transform: uppercase;
    letter-spacing: 0.6px; margin: 6px 0 2px; align-self: center; width: 100%;
}
.msgr-day-sep::before,.msgr-day-sep::after { content:''; flex:1; height:1px; background:rgba(0,0,0,0.08); }
.msgr-bubble--html { white-space: normal; padding: 0; overflow: hidden; }
.msgr-email-header {
    font-size: 11.5px; padding: 8px 12px 6px; border-bottom: 1px solid rgba(0,0,0,0.07); margin-bottom: 0;
}
.msgr-email-header .eh-subject { font-weight: 700; font-size: 12px; color: inherit; margin-bottom: 2px; }
.msgr-email-header .eh-field { opacity: 0.75; margin: 1px 0; }
.msgr-email-body { padding: 8px 12px; }
.msgr-email-iframe { width: 100%; border: none; display: block; min-height: 60px; }
.msgr-bubble-attachments { display: flex; flex-wrap: wrap; gap: 8px; padding: 6px 12px 8px; border-top: 1px solid rgba(0,0,0,0.06); }
.msgr-att-chip {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 4px 9px; border-radius: 6px; font-size: 11.5px;
    text-decoration: none; color: inherit;
    background: rgba(255,255,255,0.35); border: 1px solid rgba(0,0,0,0.1);
    transition: background 0.15s;
}
.msgr-att-chip:hover { background: rgba(255,255,255,0.6); }
.sent .msgr-att-chip { background: rgba(255,255,255,0.18); color: rgba(255,255,255,0.92); border-color: rgba(255,255,255,0.2); }
.sent .msgr-att-chip:hover { background: rgba(255,255,255,0.28); }
.msgr-att-image, .msgr-att-video, .msgr-att-audio {
    display: flex; flex-direction: column; gap: 4px; padding: 6px;
    border-radius: 8px; background: rgba(255,255,255,0.3); border: 1px solid rgba(0,0,0,0.08);
    max-width: 280px;
}
.msgr-att-image span, .msgr-att-video span, .msgr-att-audio span {
    font-size: 10.5px; color: rgba(0,0,0,0.45); word-break: break-all;
}
.sent .msgr-att-image span, .sent .msgr-att-video span, .sent .msgr-att-audio span { color: rgba(255,255,255,0.6); }

/* Collapse: older messages hidden until user expands */
.msgr-collapsed { display: none !important; }
.msgr-older-banner {
    display: flex; justify-content: center;
    padding: 6px 12px 2px;
}
.msgr-older-btn {
    background: none; border: 1px solid rgba(0,0,0,0.12);
    border-radius: 20px; padding: 4px 14px; font-size: 11.5px;
    color: #64748b; cursor: pointer; transition: all 0.15s;
}
.msgr-older-btn:hover { background: rgba(0,0,0,0.05); color: #334155; }
.msgr-composer-top { display: flex; align-items: center; gap: 10px; }
.msgr-select {
    border: 1px solid rgba(0,0,0,0.12); border-radius: 8px;
    padding: 6px 10px; font-size: 12.5px;
    background: rgba(249,250,251,0.8);
    color: #374151; cursor: pointer; outline: none;
}
.msgr-select:focus { border-color: #0d6efd; }

.msgr-composer-row { display: flex; gap: 8px; align-items: flex-end; }
.msgr-textarea {
    flex: 1; border: 1px solid rgba(0,0,0,0.12); border-radius: 10px;
    padding: 9px 12px; font-size: 13.5px; resize: none;
    font-family: inherit; color: #111; outline: none;
    background: rgba(255,255,255,0.75);
    transition: border-color 0.15s, background 0.15s; line-height: 1.4;
    min-height: 42px; max-height: 120px;
}
.msgr-textarea:focus { border-color: #0d6efd; background: rgba(255,255,255,0.95); }
.msgr-send-btn {
    width: 42px; height: 42px; border-radius: 50%;
    background: rgba(13,110,253,0.88); color: #fff; border: none;
    cursor: pointer; display: flex; align-items: center; justify-content: center;
    flex-shrink: 0; transition: background 0.15s, transform 0.15s;
}
.msgr-send-btn:hover { background: #0a58ca; transform: scale(1.05); }

/* ── Panel edge/corner resize handles ─────────────────────────────────────── */
.msgr-rs {
    position: absolute; z-index: 20;
    user-select: none; touch-action: none;
    background: transparent;
    transition: background 120ms ease, box-shadow 120ms ease;
}
/* top edge — sits entirely above the panel */
.msgr-rs-n  { top: -6px;  left: 14px; right: 14px; height: 6px; cursor: n-resize; }
/* left & right edges — sit entirely outside the panel sides */
.msgr-rs-w  { left: -6px; top: 14px; bottom: 0; width: 6px; cursor: w-resize; }
.msgr-rs-e  { right: -6px; top: 14px; bottom: 0; width: 6px; cursor: e-resize; }
/* corners — 36×36 hit area. Visual arc drawn entirely via ::before. */
.msgr-rs-nw { top: 0; left: 0;  width: 36px; height: 36px; cursor: nw-resize; }
.msgr-rs-ne { top: 0; right: 0; width: 36px; height: 36px; cursor: ne-resize; }

/* Edge hover — same intensity as internal split handles */
.msgr-rs-n:hover,  .msgr-rs-n.dragging,
.msgr-rs-w:hover,  .msgr-rs-w.dragging,
.msgr-rs-e:hover,  .msgr-rs-e.dragging  { background: rgba(13,110,253,0.2); }

/* Corner arc — ::before is a 48×48 circle ring (border:6px, box-sizing:border-box).
   Inner radius = 48/2 - 6 = 18px = panel border-radius → ring starts flush at the
   panel's curved edge; outer radius = 24px → 6px strip outside, matching edge width.
   NW ::before: top:-6px left:-6px  → center at panel (18,18) = NW arc centre.
   NE ::before: top:-6px right:-6px → center at panel (panelW-18, 18) = NE arc centre.
   clip-path clips the ring to just the relevant outer quadrant. */
.msgr-rs-nw::before, .msgr-rs-ne::before {
    content: ''; position: absolute;
    width: 48px; height: 48px; box-sizing: border-box;
    border-radius: 50%;
    border: 6px solid transparent;
    pointer-events: none;
    transition: border-color 120ms ease;
}
.msgr-rs-nw::before { top: -6px; left: -6px; }
.msgr-rs-ne::before { top: -6px; right: -6px; }
.msgr-rs-nw:hover::before, .msgr-rs-nw.dragging::before {
    border-color: rgba(13,110,253,0.2);
    /* Outer arc (r=24) CW from (0,24)→(24,0), inner arc (r=18) CCW back (24,6)→(6,24).
       Clip boundary IS the arc strip — no rectangle, no remaining ring. */
    clip-path: path('M 0 24 A 24 24 0 0 1 24 0 L 24 6 A 18 18 0 0 0 6 24 Z');
}
.msgr-rs-ne:hover::before, .msgr-rs-ne.dragging::before {
    border-color: rgba(13,110,253,0.2);
    clip-path: path('M 24 0 A 24 24 0 0 1 48 24 L 42 24 A 18 18 0 0 0 24 6 Z');
}

/* Wall-side corner + edge: hide whichever is pressed against the docked wall */
.msgr-panel.panel-right .msgr-rs-ne,
.msgr-panel.panel-right .msgr-rs-e  { display: none; }
.msgr-panel.panel-left  .msgr-rs-nw,
.msgr-panel.panel-left  .msgr-rs-w  { display: none; }

/* ── Internal split handles (H = sidebar/conv, V = thread/composer) ────────── */
.msgr-h-resize {
    width: 5px; flex-shrink: 0; cursor: col-resize;
    background: rgba(0,0,0,0.05);
    border-left:  1px solid rgba(255,255,255,0.25);
    border-right: 1px solid rgba(255,255,255,0.25);
    transition: background 0.15s;
    display: flex; align-items: center; justify-content: center;
}
.msgr-h-resize::after {
    content:''; width:1px; height:32px; border-radius:1px;
    background: rgba(0,0,0,0.18);
}
.msgr-h-resize:hover, .msgr-h-resize.dragging { background: rgba(13,110,253,0.2); }

.msgr-v-resize {
    height: 5px; flex-shrink: 0; cursor: row-resize; display: none;
    background: rgba(0,0,0,0.05);
    border-top:    1px solid rgba(255,255,255,0.25);
    border-bottom: 1px solid rgba(255,255,255,0.25);
    transition: background 0.15s;
    align-items: center; justify-content: center;
}
.msgr-v-resize::after {
    content:''; height:1px; width:32px; border-radius:1px;
    background: rgba(0,0,0,0.18);
}
.msgr-v-resize:hover, .msgr-v-resize.dragging { background: rgba(13,110,253,0.2); }
.msgr-v-resize.visible { display: flex; }

/* ── Responsive ───────────────────────────────────────────────────────────── */
@media (max-width: 600px) {
    .msgr-panel { width: 100vw !important; height: 92vh; border-radius: 16px 16px 0 0 !important; left: 0 !important; right: 0 !important; bottom: 0 !important; }
    .msgr-sidebar { width: 110px; min-width: 80px; }
    .msgr-lead-info { display: none; }
    .msgr-lead-avatar { margin: 0 auto; }
    .msgr-rs, .msgr-h-resize { display: none !important; }
}

/* ── Pane maximize buttons ──────────────────────────────────────────────────── */
.msgr-pane-max-btn {
    display: inline-flex; align-items: center; justify-content: center;
    width: 26px; height: 26px; border-radius: 5px; padding: 0;
    border: none; background: transparent; color: #9ca3af;
    cursor: pointer; flex-shrink: 0;
    transition: background 0.12s, color 0.12s;
}
.msgr-pane-max-btn:hover { background: rgba(0,0,0,0.07); color: #374151; }
.msgr-pane-max-btn.pane-focused {
    color: #0d6efd; background: rgba(13,110,253,0.12);
}
/* The conv-header version needs a round shape to match .msgr-refresh-btn */
#msgrThreadMaxBtn {
    width: 32px; height: 32px; border-radius: 50%;
    border: 1.5px solid #e5e7eb; color: #6b7280;
    transition: color 0.15s, border-color 0.15s, background 0.15s;
}
#msgrThreadMaxBtn:hover { color: #111; border-color: #9ca3af; background: transparent; }
#msgrThreadMaxBtn.pane-focused { color: #0d6efd; border-color: #0d6efd; background: rgba(13,110,253,0.07); }

/* ── Pane focus (maximize) states ──────────────────────────────────────────── */
@keyframes msgrPaneFocusIn {
    from { opacity: 0.55; transform: scale(0.988); }
    to   { opacity: 1;    transform: scale(1); }
}

/* Sidebar focused — sidebar expands to full panel width */
.msgr-body.pane-focus-sidebar .msgr-h-resize { display: none !important; }
.msgr-body.pane-focus-sidebar .msgr-conv     { display: none !important; }
.msgr-body.pane-focus-sidebar .msgr-sidebar  {
    flex: 1 1 0; width: auto !important; min-width: 0 !important;
    animation: msgrPaneFocusIn 0.18s ease;
}

/* Thread focused — message thread takes the full panel space */
.msgr-body.pane-focus-thread .msgr-sidebar  { display: none !important; }
.msgr-body.pane-focus-thread .msgr-h-resize { display: none !important; }
.msgr-body.pane-focus-thread .msgr-composer { display: none !important; }
.msgr-body.pane-focus-thread .msgr-v-resize { display: none !important; }
.msgr-body.pane-focus-thread .msgr-conv     { animation: msgrPaneFocusIn 0.18s ease; }

/* Composer focused — composer expands for deep, distraction-free writing */
.msgr-body.pane-focus-composer .msgr-sidebar   { display: none !important; }
.msgr-body.pane-focus-composer .msgr-h-resize  { display: none !important; }
.msgr-body.pane-focus-composer .msgr-thread    { display: none !important; }
.msgr-body.pane-focus-composer .msgr-v-resize  { display: none !important; }
.msgr-body.pane-focus-composer .msgr-composer  { flex: 1 1 0 !important; }
.msgr-body.pane-focus-composer .msgr-rich-body {
    flex: 1; min-height: 0; max-height: none;
}
.msgr-body.pane-focus-composer .msgr-textarea  {
    flex: 1; min-height: 0; max-height: none; height: auto;
}
.msgr-body.pane-focus-composer .msgr-conv      { animation: msgrPaneFocusIn 0.18s ease; }

/* Subtle top-accent stripe on the focused pane */
.msgr-body.pane-focus-sidebar  .msgr-sidebar  { box-shadow: inset 0 3px 0 rgba(13,110,253,0.3); }
.msgr-body.pane-focus-thread   .msgr-conv     { box-shadow: inset 0 3px 0 rgba(13,110,253,0.25); }
.msgr-body.pane-focus-composer .msgr-composer { box-shadow: inset 0 3px 0 rgba(13,110,253,0.3); }

/* ── v-resized: composer got an explicit height via the split handle drag ── */
/* Let the rich body / textarea fill that space instead of hitting max-height */
.msgr-conv.v-resized .msgr-composer { overflow: hidden; }
.msgr-conv.v-resized .msgr-rich-body {
    flex: 1; min-height: 0; max-height: none;
}
.msgr-conv.v-resized .msgr-textarea {
    flex: 1; min-height: 0; max-height: none; height: auto;
}
</style>

<script>
(function () {
    /* ══════════════════════════════════════════════════════════════════════
       FAB DRAG — edge-snapping, persisted, touch + mouse
    ══════════════════════════════════════════════════════════════════════ */
    const fab = document.getElementById('messengerFab');

    const FAB_W = 58, FAB_H = 58;
    const SNAP_MARGIN = 8;    // gap from window edge when docked
    const DRAG_THRESHOLD = 5; // px before drag starts

    let fabPos = loadFabPos();  // { side:'right'|'left', topPx:number }
    let dragging = false, didDrag = false;
    let startClientX, startClientY, startTop;
    let currentTopPx = fabPos.topPx;

    function loadFabPos() {
        try {
            const saved = JSON.parse(localStorage.getItem('msgrFabPos') || '{}');
            return { side: saved.side === 'left' ? 'left' : 'right', topPx: Number(saved.topPx) || window.innerHeight - 90 };
        } catch { return { side: 'right', topPx: window.innerHeight - 90 }; }
    }

    function saveFabPos() {
        try { localStorage.setItem('msgrFabPos', JSON.stringify({ side: fabPos.side, topPx: fabPos.topPx })); } catch {}
    }

    function clampTop(t) {
        return Math.max(SNAP_MARGIN, Math.min(window.innerHeight - FAB_H - SNAP_MARGIN, t));
    }

    function applyFabPos(animate) {
        fab.style.transition = animate ? 'top 0.28s cubic-bezier(0.34,1.22,0.64,1), left 0.28s cubic-bezier(0.34,1.22,0.64,1), right 0.28s cubic-bezier(0.34,1.22,0.64,1)' : 'none';
        fab.style.top  = fabPos.topPx + 'px';
        if (fabPos.side === 'right') {
            fab.style.right = SNAP_MARGIN + 'px';
            fab.style.left  = 'auto';
            fab.classList.remove('docked-left');
            fab.classList.add('docked-right');
        } else {
            fab.style.left  = SNAP_MARGIN + 'px';
            fab.style.right = 'auto';
            fab.classList.remove('docked-right');
            fab.classList.add('docked-left');
        }
        positionPanel();
    }

    function positionPanel() {
        const panel = document.getElementById('messengerPanel');
        if (fabPos.side === 'right') {
            panel.classList.remove('panel-left');
            panel.classList.add('panel-right');
        } else {
            panel.classList.remove('panel-right');
            panel.classList.add('panel-left');
        }
        // Equal gap top and bottom: bottom offset = (viewport - panel) / 2
        const gap = Math.max(8, Math.floor((window.innerHeight - panel.offsetHeight) / 2));
        panel.style.bottom = gap + 'px';
    }

    /* ── Pointer events (handles both mouse & touch) ─────────────────── */
    fab.addEventListener('pointerdown', function (e) {
        if (e.button !== undefined && e.button !== 0) return;
        e.preventDefault();
        fab.setPointerCapture(e.pointerId);
        dragging  = false;
        didDrag   = false;
        startClientX = e.clientX;
        startClientY = e.clientY;
        startTop  = fabPos.topPx;
        currentTopPx = fabPos.topPx;
        fab.style.transition = 'none';
    });

    fab.addEventListener('pointermove', function (e) {
        if (!fab.hasPointerCapture(e.pointerId)) return;
        const dx = e.clientX - startClientX;
        const dy = e.clientY - startClientY;

        if (!dragging && Math.hypot(dx, dy) < DRAG_THRESHOLD) return;
        if (!dragging) { dragging = true; didDrag = true; fab.classList.add('dragging'); }

        currentTopPx = clampTop(startTop + dy);
        fab.style.top = currentTopPx + 'px';

        // Float freely left/right while dragging
        const freeLeft = e.clientX - FAB_W / 2;
        fab.style.left  = freeLeft + 'px';
        fab.style.right = 'auto';
    });

    fab.addEventListener('pointerup', function (e) {
        if (!dragging && !didDrag) { toggleMessenger(); return; }
        fab.classList.remove('dragging');
        dragging = false;

        fabPos.topPx = currentTopPx;
        fabPos.side  = (e.clientX < window.innerWidth / 2) ? 'left' : 'right';
        saveFabPos();
        applyFabPos(true);
    });

    // Init position on load
    applyFabPos(false);

    // Re-clamp on resize
    window.addEventListener('resize', function () {
        fabPos.topPx = clampTop(fabPos.topPx);
        applyFabPos(false);
    });

    /* ══════════════════════════════════════════════════════════════════════
       MESSENGER LOGIC
    ══════════════════════════════════════════════════════════════════════ */
    let allLeads    = [];
    let activeEmail  = null;
    let activeMobile = null;
    const _leadCache = {}; // email.toLowerCase() → {lead_name, company_name, mobile}
    let leadEmails   = [];   // all emails parsed from current lead
    let leadPhones   = [];   // all phones parsed from current lead
    let _threadMsgMap = new Map(); // message_id → full message object, for reply/forward

    let pollTimer   = null;

    const panel      = document.getElementById('messengerPanel');
    const backdrop   = document.getElementById('messengerBackdrop');
    const leadList   = document.getElementById('msgrLeadList');
    const thread     = document.getElementById('msgrThread');
    const emptyState = document.getElementById('msgrEmptyState');
    const composer   = document.getElementById('msgrComposer');
    const convHeader = document.getElementById('msgrConvHeader');
    const convName   = document.getElementById('msgrConvName');
    const convSub    = document.getElementById('msgrConvSub');
    const convAvatar = document.getElementById('msgrConvAvatar');
    const refreshBtn = document.getElementById('msgrRefreshBtn');
    const input      = document.getElementById('msgrInput');
    const sidebar    = panel.querySelector('.msgr-sidebar');
    const convArea   = panel.querySelector('.msgr-conv');

    /* ── Panel edge/corner resize ──────────────────────────────────────── */
    (function() {
        const MIN_W = 480, MIN_H = 300;
        const MAX_W = () => Math.floor(window.innerWidth  * 0.97);
        const MAX_H = () => Math.floor(window.innerHeight * 0.95);

        // Restore persisted size
        try {
            const s = JSON.parse(localStorage.getItem('msgrPanelSize') || '{}');
            if (s.w) panel.style.width  = Math.min(s.w, MAX_W()) + 'px';
            if (s.h) panel.style.height = Math.min(s.h, MAX_H()) + 'px';
        } catch {}

        const rsHandles = {
            msgrRsN:  'n',
            msgrRsW:  'w',
            msgrRsE:  'e',
            msgrRsNw: 'nw',
            msgrRsNe: 'ne',
        };

        Object.entries(rsHandles).forEach(([id, dir]) => {
            const el = document.getElementById(id);
            if (!el) return;
            let startX, startY, startW, startH;

            el.addEventListener('pointerdown', function(e) {
                if (e.button !== 0) return;
                e.preventDefault(); e.stopPropagation();
                el.setPointerCapture(e.pointerId);
                el.classList.add('dragging');
                startX = e.clientX; startY = e.clientY;
                startW = panel.offsetWidth;
                startH = panel.offsetHeight;
            });

            el.addEventListener('pointermove', function(e) {
                if (!el.hasPointerCapture(e.pointerId)) return;
                const dx = e.clientX - startX;
                const dy = e.clientY - startY;

                if (dir.includes('n')) {
                    panel.style.height = Math.max(MIN_H, Math.min(MAX_H(), startH - dy)) + 'px';
                    // Keep bottom gap equal to top gap as height changes
                    const gap = Math.max(8, Math.floor((window.innerHeight - panel.offsetHeight) / 2));
                    panel.style.bottom = gap + 'px';
                }
                // w = drag left increases width (correct for right-anchored panel)
                if (dir.includes('w')) {
                    panel.style.width  = Math.max(MIN_W, Math.min(MAX_W(), startW - dx)) + 'px';
                }
                // e = drag right increases width (correct for left-anchored panel)
                if (dir.includes('e') && !dir.includes('w')) {
                    panel.style.width  = Math.max(MIN_W, Math.min(MAX_W(), startW + dx)) + 'px';
                }
            });

            el.addEventListener('pointerup', function(e) {
                el.releasePointerCapture(e.pointerId);
                el.classList.remove('dragging');
                // Re-balance vertical gap after resize settles
                const gap = Math.max(8, Math.floor((window.innerHeight - panel.offsetHeight) / 2));
                panel.style.bottom = gap + 'px';
                try { localStorage.setItem('msgrPanelSize', JSON.stringify({ w: panel.offsetWidth, h: panel.offsetHeight })); } catch {}
            });
        });

        window.addEventListener('resize', function() {
            if (panel.offsetWidth  > MAX_W()) panel.style.width  = MAX_W() + 'px';
            if (panel.offsetHeight > MAX_H()) panel.style.height = MAX_H() + 'px';
            const gap = Math.max(8, Math.floor((window.innerHeight - panel.offsetHeight) / 2));
            panel.style.bottom = gap + 'px';
        });
    })();

    /* ── Horizontal split (sidebar width) ─────────────────────────────── */
    (function() {
        const bar = document.getElementById('msgrHResize');
        if (!bar) return;
        let startX, startW;
        bar.addEventListener('pointerdown', function(e) {
            if (e.button !== 0) return;
            e.preventDefault();
            bar.setPointerCapture(e.pointerId);
            bar.classList.add('dragging');
            startX = e.clientX;
            startW = sidebar.offsetWidth;
        });
        bar.addEventListener('pointermove', function(e) {
            if (!bar.hasPointerCapture(e.pointerId)) return;
            const newW = Math.max(160, Math.min(520, startW + (e.clientX - startX)));
            sidebar.style.width    = newW + 'px';
            sidebar.style.minWidth = '0';
        });
        bar.addEventListener('pointerup', function(e) {
            bar.classList.remove('dragging');
            bar.releasePointerCapture(e.pointerId);
        });
    })();

    /* ── Vertical split (thread vs composer) — fully flexible ──────────── */
    (function() {
        const bar = document.getElementById('msgrVResize');
        if (!bar) return;
        let startY, startThreadH, availH;
        bar.addEventListener('pointerdown', function(e) {
            if (e.button !== 0) return;
            e.preventDefault();
            bar.setPointerCapture(e.pointerId);
            bar.classList.add('dragging');
            startY       = e.clientY;
            startThreadH = thread.getBoundingClientRect().height;
            // Anchor availH to the container's true height on every drag start so
            // repeated drags don't compound rounding errors from the previous drag.
            const headerH = convHeader.style.display !== 'none'
                ? convHeader.getBoundingClientRect().height : 0;
            availH = convArea.getBoundingClientRect().height - headerH
                   - bar.getBoundingClientRect().height;
        });
        bar.addEventListener('pointermove', function(e) {
            if (!bar.hasPointerCapture(e.pointerId)) return;
            const dy = e.clientY - startY;
            const minComposer = 76; // ≈ 2 cm
            const threadH   = Math.max(0, Math.min(availH - minComposer, startThreadH + dy));
            const composerH = availH - threadH;
            // border-box: style.height == visual height == next getBoundingClientRect read → no drift
            thread.style.boxSizing   = 'border-box';
            thread.style.height      = threadH   + 'px';
            thread.style.flex        = 'none';
            composer.style.boxSizing = 'border-box';
            composer.style.height    = composerH + 'px';
            composer.style.flex      = 'none';
            convArea.classList.add('v-resized');
        });
        bar.addEventListener('pointerup', function(e) {
            bar.classList.remove('dragging');
            bar.releasePointerCapture(e.pointerId);
        });
    })();

    /* ── Open / close ──────────────────────────────────────────────────── */
    window.toggleMessenger = function () {
        panel.classList.contains('open') ? closeMessenger() : openMessenger();
    };
    window.openMessenger = function () {
        positionPanel();
        panel.classList.add('open');
        backdrop.classList.add('open');
        document.body.style.overflow = 'hidden';
        // If the badge shows unread messages, switch to Inbox so they're visible
        const _unread = typeof window.getFabUnreadTotal === 'function' ? window.getFabUnreadTotal() : 0;
        if (_unread > 0 && _ibxFolder !== 'inbox') {
            _ibxFolder = 'inbox';
            const _fsel = document.getElementById('msgrFolderSel');
            if (_fsel) _fsel.value = 'inbox';
            document.getElementById('msgrEmptyBinBtn').style.display = 'none';
        }
        loadInboxThreads();
    };
    window.closeMessenger = function () {
        panel.classList.remove('open');
        backdrop.classList.remove('open');
        document.body.style.overflow = '';
        clearPoll();
    };
    window.openFreeCompose = function(defaultChannel) {
        openMessenger();
        activeEmail  = null;
        activeMobile = null;
        clearPoll();
        convName.textContent   = 'New Message';
        convSub.textContent    = 'Enter a recipient in the To / Phone field';
        convAvatar.textContent = '+';
        convHeader.style.display = 'flex';
        if (refreshBtn) refreshBtn.style.display = 'none';
        emptyState.style.display = 'none';
        thread.style.display     = 'none';
        document.getElementById('msgrVResize').classList.remove('visible');
        composer.style.display = 'flex';
        clearComposerContent();
        const ch = defaultChannel || 'email';
        window.switchMsgrChannel(ch);
        if (ch === 'email') {
            msgrClearChips('msgrToChips');
            document.getElementById('msgrToInput')?.focus();
        } else {
            msgrClearChips('msgrPhoneChips');
            document.getElementById('msgrPhoneInput')?.focus();
        }
    };

    window.openMessengerForLead = function(email, name, company, mobile) {
        openMessenger();
        // If threads already loaded, select immediately; otherwise wait for load
        const trySelect = () => {
            if (typeof window.selectLead === 'function') window.selectLead(email, name, company, mobile);
        };
        if (allLeads.length > 0) { trySelect(); }
        else { setTimeout(trySelect, 500); }
    };

    /* ── Inbox state ───────────────────────────────────────────────────── */
    let _ibxFolder = 'inbox';
    let _ibxStatus = 'all';

    function _fmtEmailName(email) {
        if (!email) return 'Unknown';
        return email.split('@')[0].replace(/[._+]/g,' ').replace(/\b\w/g, c => c.toUpperCase());
    }

    function _ibxRelTime(ts) {
        if (!ts) return '';
        const d = new Date(ts.replace(' ','T')), now = new Date(), diff = now - d;
        if (isNaN(diff)) return '';
        const mins = Math.floor(diff/60000);
        if (mins < 1) return 'now';
        if (mins < 60) return mins+'m';
        if (d.toDateString() === now.toDateString()) return d.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'});
        const yest = new Date(now); yest.setDate(now.getDate()-1);
        if (d.toDateString() === yest.toDateString()) return 'Yesterday';
        return d.toLocaleDateString([],{month:'short',day:'numeric'});
    }

    /* ── Load thread list ──────────────────────────────────────────────── */
    async function loadInboxThreads() {
        leadList.innerHTML = '<li class="msgr-list-placeholder">Loading…</li>';
        const fd = new FormData();
        fd.append('action', 'fetch_inbox_threads');
        fd.append('folder', _ibxFolder);
        fd.append('status', _ibxStatus);
        const q = document.getElementById('msgrSearch')?.value.trim() || '';
        if (q) fd.append('search', q);
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') {
                allLeads = (data.threads || []).map(t => {
                    const name = [t.first_name, t.last_name].filter(Boolean).join(' ') || _fmtEmailName(t.lead_email);
                    const key  = (t.lead_email || '').toLowerCase();
                    if (key) _leadCache[key] = { lead_name: name, company_name: t.company_name || '', mobile: t.mobile || '' };
                    return {
                        email:        t.lead_email,
                        lead_name:    name,
                        company_name: t.company_name || '',
                        mobile:       t.mobile || '',
                        unread_count: t.unread_count || 0,
                        last_body:    t.snippet || '',
                        subject:      t.subject || '',
                        created_at:   t.created_at || '',
                        direction:    t.direction || '',
                    };
                });
                // Drafts folder: prepend any localStorage-only drafts (server save may still be pending)
                if (_ibxFolder === 'draft') {
                    const serverEmails = new Set(allLeads.map(l => l.email.toLowerCase()));
                    const localOnly = Object.entries(draftMap)
                        .filter(([em, d]) => !serverEmails.has(em.toLowerCase()) && draftHasContent(d))
                        .map(([em, d]) => {
                            const cached = _leadCache[em.toLowerCase()] || {};
                            return {
                            email:        em,
                            lead_name:    cached.lead_name || _fmtEmailName(em),
                            company_name: cached.company_name || '',
                            mobile:       cached.mobile || '',
                            unread_count: 0,
                            last_body:    draftPreviewText(d),
                            subject:      d.subject || '',
                            created_at:   '',
                        };
                        });
                    if (localOnly.length) allLeads = [...localOnly, ...allLeads];
                }
                renderLeadList(allLeads);
                _updateNavBadge();
            } else {
                leadList.innerHTML = '<li class="msgr-list-placeholder">Failed to load.</li>';
            }
        } catch {
            leadList.innerHTML = '<li class="msgr-list-placeholder">Network error.</li>';
        }
    }
    window.loadLeads = loadInboxThreads; // keep alias
    window.pollImap  = pollImap;
    window.clearLeadUnreadBadge = function(email) {
        const lead = allLeads.find(l => l.email === email);
        if (lead) { lead.unread_count = 0; renderLeadList(allLeads); }
    };
    window.triggerMessengerRefresh = function() {
        if (activeEmail) loadMessages(true);
        refreshLeadsSilent();
    };

    function _updateNavBadge() { /* inbox nav item removed */ }

    async function refreshLeadsSilent() {
        const fd = new FormData();
        fd.append('action', 'fetch_inbox_threads');
        fd.append('folder', _ibxFolder);
        fd.append('status', _ibxStatus);
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') {
                allLeads = (data.threads || []).map(t => ({
                    email: t.lead_email,
                    lead_name: [t.first_name, t.last_name].filter(Boolean).join(' ') || _fmtEmailName(t.lead_email),
                    company_name: t.company_name || '',
                    mobile: t.mobile || '',
                    unread_count: t.unread_count || 0,
                    last_body: t.snippet || '',
                    subject: t.subject || '',
                    created_at: t.created_at || '',
                }));
                renderLeadList(allLeads);
                _updateNavBadge();
            }
        } catch {}
    }

    async function pollImap() {
        const fd = new FormData();
        fd.append('action', 'poll_imap');
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            return (data.imported || 0);
        } catch { return 0; }
    }

    function renderLeadList(leads) {
        if (!leads.length) {
            const empMsg = _ibxFolder === 'bin' ? 'Bin is empty.' : 'No emails found.';
            leadList.innerHTML = `<li class="msgr-list-placeholder">${empMsg}</li>`;
            return;
        }
        leadList.innerHTML = leads.map(l => {
            const name    = (l.lead_name || '').trim() || _fmtEmailName(l.email);
            const initial = name.charAt(0).toUpperCase();
            const unread  = parseInt(l.unread_count || 0);
            const isDraft = _ibxFolder === 'draft';
            const unreadBadge = unread > 0
                ? `<span class="msgr-unread-badge">${unread > 99 ? '99+' : unread}</span>`
                : '';
            // Draft indicator takes priority in draft folder; otherwise show snippet
            let preview;
            if (isDraft && draftHasContent(draftMap[l.email])) {
                preview = escHtml(draftPreviewText(draftMap[l.email]));
            } else {
                preview = l.last_body ? escHtml(l.last_body) : '<em style="color:#bbb">No preview</em>';
            }
            const subjLine = l.subject
                ? escHtml(l.subject)
                : '<em style="color:#bbb">(no subject)</em>';
            const timeStr  = _ibxRelTime(l.created_at);
            const _isActive = activeEmail && activeEmail === l.email;
            const delTitle = _ibxFolder === 'draft' ? 'Discard draft' : 'Move to Bin';
            const delBtn = _ibxFolder === 'bin'
                ? `<button class="msgr-thread-restore" title="Restore to original folder" data-restore-email="${escHtml(l.email)}">
                       <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 .49-4.5"/></svg>
                   </button>`
                : `<button class="msgr-thread-del" title="${delTitle}" data-del-email="${escHtml(l.email)}">
                       <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>
                   </button>`;
            return `<li class="msgr-lead-item${_isActive ? ' active' : ''}${unread > 0 ? ' has-unread' : ''}"
                data-email="${escHtml(l.email)}" data-name="${escHtml(name)}"
                data-company="${escHtml(l.company_name||'')}" data-mobile="${escHtml(l.mobile||'')}"
                onclick="selectLead(this.dataset.email,this.dataset.name,this.dataset.company,this.dataset.mobile)">
                <div class="msgr-lead-avatar">${initial}</div>
                <div class="msgr-lead-info" style="min-width:0;flex:1">
                    <div class="msgr-thread-top-row">
                        <div class="msgr-lead-name" style="min-width:0;flex:1">${escHtml(name)}${unreadBadge}</div>
                        <span class="msgr-thread-time">${timeStr}</span>
                    </div>
                    <div class="msgr-thread-subj">${subjLine}</div>
                    <div class="msgr-lead-preview">${preview}</div>
                </div>
                ${delBtn}
            </li>`;
        }).join('');
    }

    let _searchTimer = null;
    let _searchMode  = false; // true while search results are shown

    window.filterLeadsList = function(q) {
        const term = q.trim();
        clearTimeout(_searchTimer);
        if (!term) {
            _searchMode = false;
            renderLeadList(allLeads);
            return;
        }
        // Instant client-side filter on existing threads
        const lower = term.toLowerCase();
        const local = allLeads.filter(l =>
            (l.lead_name||'').toLowerCase().includes(lower) ||
            (l.email||'').toLowerCase().includes(lower) ||
            (l.company_name||'').toLowerCase().includes(lower) ||
            (l.subject||'').toLowerCase().includes(lower)
        );
        renderLeadList(local);
        // Then search all leads server-side after 300ms
        _searchTimer = setTimeout(async () => {
            try {
                const fd = new FormData();
                fd.append('action', 'fetch_messenger_leads');
                fd.append('q', term);
                const res  = await fetch('staff-dashboard.php', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd});
                const data = await res.json();
                if (data.status === 'success') {
                    _searchMode = true;
                    // Merge: leads from server, shaped like thread objects
                    const results = (data.leads || []).map(l => ({
                        email:        l.email,
                        lead_name:    (l.lead_name||'').trim() || _fmtEmailName(l.email),
                        company_name: l.company_name || '',
                        mobile:       l.mobile || '',
                        unread_count: l.unread_count || 0,
                        last_body:    l.last_body || '',
                        subject:      '',
                        created_at:   l.last_at || '',
                    }));
                    renderLeadList(results);
                }
            } catch {}
        }, 300);
    };

    /* ── Inbox folder / status controls ───────────────────────────────── */
    window.msgrSetFolder = function(folder) {
        _ibxFolder = folder;
        document.getElementById('msgrEmptyBinBtn').style.display = folder === 'bin' ? 'block' : 'none';
        const _fsel = document.getElementById('msgrFolderSel');
        if (_fsel) _fsel.value = folder;
        loadInboxThreads();
    };
    window.msgrSetStatus = function(status) {
        _ibxStatus = status;
        loadInboxThreads();
    };
    // Delegated handler for the trash button (data-del-email attribute)
    leadList.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-del-email]');
        if (!btn) return;
        e.stopPropagation();
        const email = btn.dataset.delEmail;
        if (!email) return;
        msgrDeleteFromFolder(email);
    }, true);

    // Delegated handler for the restore button (data-restore-email attribute)
    leadList.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-restore-email]');
        if (!btn) return;
        e.stopPropagation();
        const email = btn.dataset.restoreEmail;
        if (!email) return;
        msgrRestoreThread(email);
    }, true);

    function _deselectIfActive(email) {
        if (activeEmail !== email) return;
        activeEmail = null;
        activeMobile = null;
        clearPoll();
        document.getElementById('msgrConvHeader').style.display = 'none';
        document.getElementById('msgrThread').style.display = 'none';
        document.getElementById('msgrComposer').style.display = 'none';
        document.getElementById('msgrEmptyState').style.display = 'flex';
        document.getElementById('msgrVResize').classList.remove('visible');
    }

    function msgrDeleteFromFolder(email) {
        if (_ibxFolder === 'draft') {
            // Clear localStorage draft immediately so the contact vanishes from the list at once
            delete draftMap[email];
            persistDrafts();
            clearTimeout(_svrDraftTimer);
            delete _svrDraftIds[email];
        }
        _deselectIfActive(email);
        const fd = new FormData();
        fd.append('action', 'bin_thread');
        fd.append('lead_email', email);
        fd.append('folder', _ibxFolder);
        fetch('staff-dashboard.php', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd})
            .then(() => loadInboxThreads())
            .catch(() => {});
    }

    window.msgrBinThread = function(e, email) {
        if (e) e.stopPropagation();
        msgrDeleteFromFolder(email);
    };
    window.msgrEmptyBin = function() {
        if (!confirm('Permanently delete all emails in Bin? This cannot be undone.')) return;
        const fd = new FormData();
        fd.append('action', 'empty_bin');
        fetch('staff-dashboard.php', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd})
            .then(() => loadInboxThreads())
            .catch(() => {});
    };

    function msgrRestoreThread(email) {
        _deselectIfActive(email);
        const fd = new FormData();
        fd.append('action', 'restore_thread');
        fd.append('lead_email', email);
        fetch('staff-dashboard.php', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd})
            .then(() => loadInboxThreads())
            .catch(() => {});
    }

    /* ── Select lead ───────────────────────────────────────────────────── */
    window.selectLead = function (email, name, company, mobile) {
        _threadExpanded = false; // collapse older messages for each new contact
        closeNotePopup();
        activeEmail  = email;
        activeMobile = mobile || null;
        clearPoll();
        convName.textContent = name;
        convSub.textContent  = [company, email].filter(Boolean).join(' · ');
        convAvatar.textContent = name.charAt(0).toUpperCase();
        convHeader.style.display = 'flex';
        if (refreshBtn) refreshBtn.style.display = 'flex';
        emptyState.style.display = 'none';
        // Reset any custom split so each conversation starts with default layout
        thread.style.height      = ''; thread.style.flex      = ''; thread.style.boxSizing   = '';
        composer.style.height    = ''; composer.style.flex    = ''; composer.style.boxSizing = '';
        convArea.classList.remove('v-resized');
        thread.style.display = 'flex';
        document.getElementById('msgrVResize').classList.add('visible');
        composer.style.display = 'flex';
        document.querySelectorAll('.msgr-lead-item').forEach(el => el.classList.toggle('active', el.dataset.email === email));
        loadMessages();
        pollImap().then(n => { if (n > 0) { loadMessages(true); refreshLeadsSilent(); } });
        if (typeof window.markLeadMessagesRead === 'function') window.markLeadMessagesRead(email);
        startPoll();
        input.focus();
    };

    /* ── Load / render messages ────────────────────────────────────────── */
    async function loadMessages(silent = false, scrollToBottom = !silent) {
        if (!activeEmail) return;
        if (!silent) thread.innerHTML = '<div class="msgr-thread-empty">Loading…</div>';
        const fd = new FormData();
        fd.append('action','fetch_messages');
        fd.append('email', activeEmail);
        fd.append('folder', _ibxFolder);
        try {
            const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
            const data = await res.json();
            if (data.status === 'success') renderThread(data.messages || [], scrollToBottom);
        } catch {}
    }

    /* ── Active channel ───────────────────────────────────────────────── */
    let activeChannel    = 'email';
    let pendingAttachments = []; // [{token,name,size,mime,url}]

    /* ── Channel switching ────────────────────────────────────────────── */
    window.switchMsgrChannel = function(ch, el) {
        activeChannel = ch;
        document.querySelectorAll('.msgr-ch-tab').forEach(b => b.classList.toggle('active', b.dataset.ch === ch));
        const isEmail   = ch === 'email';
        const isSms     = ch === 'sms';
        document.getElementById('msgrEmailFields').style.display  = isEmail ? '' : 'none';
        document.getElementById('msgrRichToolbar').style.display  = isEmail ? '' : 'none';
        document.getElementById('msgrRichBody').style.display     = isEmail ? '' : 'none';
        document.getElementById('msgrInput').style.display        = isEmail ? 'none' : '';
        document.getElementById('msgrSmsCount').style.display     = isSms ? '' : 'none';
        document.getElementById('msgrAttachLabel').style.display  = '';
        const _phoneRow = document.getElementById('msgrPhoneRow');
        if (_phoneRow) _phoneRow.style.display = !isEmail ? 'flex' : 'none';
        if (!isEmail) {
            document.getElementById('msgrInput').focus();
        } else {
            const rb = document.getElementById('msgrRichBody');
            if (window.emailSignature && !rb.textContent.replace(/\s/g,'').length) {
                rb.innerHTML = '<p><br></p><div data-msgr-sig="1">' + window.emailSignature + '</div>';
            }
            // Move cursor to the top before the signature
            try {
                const range = document.createRange();
                range.setStart(rb.firstChild || rb, 0);
                range.collapse(true);
                const sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(range);
            } catch {}
            rb.focus();
        }
    };

    /* ── Per-lead draft storage (persisted to localStorage) ──────────── */
    const draftMap = {};
    try {
        const _stored = localStorage.getItem('msgrDrafts');
        if (_stored) Object.assign(draftMap, JSON.parse(_stored));
    } catch {}

    function persistDrafts() {
        try { localStorage.setItem('msgrDrafts', JSON.stringify(draftMap)); } catch {}
    }

    function _draftBodyText(body) {
        const tmp = document.createElement('div');
        tmp.innerHTML = body || '';
        tmp.querySelectorAll('[data-msgr-sig]').forEach(el => el.remove());
        return tmp.textContent.trim();
    }

    function draftHasContent(d) {
        if (!d) return false;
        const bodyText = _draftBodyText(d.body);
        return bodyText.length > 0 || (d.text || '').trim().length > 0 ||
               (d.attachments && d.attachments.length > 0) || (d.subject || '').trim().length > 0;
    }

    function draftPreviewText(d) {
        if (d.attachments && d.attachments.length > 0) {
            const bt = _draftBodyText(d.body);
            const tt = (d.text || '').trim();
            if (!bt && !tt) {
                return d.attachments.length === 1
                    ? '📎 ' + d.attachments[0].name
                    : '📎 ' + d.attachments.length + ' files';
            }
        }
        const text = _draftBodyText(d.body) || (d.text || '').trim();
        return text.length > 42 ? text.slice(0, 42) + '…' : (text || '(no text)');
    }

    function refreshDraftIndicator(email) {
        const li = leadList.querySelector('li[data-email="' + CSS.escape(email) + '"]');
        if (!li) return;
        const info = li.querySelector('.msgr-lead-info');
        if (!info) return;
        const existing = info.querySelector('.msgr-lead-draft');
        if (existing) existing.remove();
        const d = draftMap[email];
        if (draftHasContent(d)) {
            const el = document.createElement('div');
            el.className = 'msgr-lead-draft';
            el.textContent = '✏ ' + draftPreviewText(d);
            const nameEl = info.querySelector('.msgr-lead-name');
            if (nameEl) nameEl.insertAdjacentElement('afterend', el);
        }
    }

    function saveDraft(forEmail) {
        if (!forEmail) return;
        const d = {
            channel:   activeChannel,
            body:      document.getElementById('msgrRichBody').innerHTML,
            text:      document.getElementById('msgrInput').value,
            subject:   document.getElementById('msgrSubject').value,
            cc:        document.getElementById('msgrCcField').value,
            bcc:       document.getElementById('msgrBccField').value,
            ccVisible: document.getElementById('msgrCcRow').style.display !== 'none',
            attachments: pendingAttachments.slice(),
            chipsHTML:   document.getElementById('msgrAttachChips').innerHTML,
        };
        if (!draftHasContent(d)) {
            // Nothing real typed — remove any stale draft entry instead of saving blank
            if (draftMap[forEmail]) { delete draftMap[forEmail]; persistDrafts(); refreshDraftIndicator(forEmail); }
            return;
        }
        draftMap[forEmail] = d;
        persistDrafts();
        refreshDraftIndicator(forEmail);
        // Debounced server-side save (only for email channel)
        if (activeChannel === 'email') {
            clearTimeout(_svrDraftTimer);
            _svrDraftTimer = setTimeout(() => _saveServerDraft(forEmail), 500);
        }
    }

    let _svrDraftTimer = null;
    const _svrDraftIds = {}; // email → server draft_id

    async function _saveServerDraft(email) {
        const d = draftMap[email];
        if (!d || !draftHasContent(d)) return;
        const fd = new FormData();
        fd.append('action',     'save_draft');
        fd.append('lead_email', email);
        fd.append('body',       d.body || d.text || '');
        fd.append('subject',    d.subject || '');
        fd.append('is_html',    '1');
        if (_svrDraftIds[email]) fd.append('draft_id', _svrDraftIds[email]);
        try {
            const res  = await fetch('staff-dashboard.php', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd});
            const data = await res.json();
            if (data.status === 'success') _svrDraftIds[email] = data.draft_id;
        } catch {}
    }

    function clearComposerContent() {
        document.getElementById('msgrRichBody').innerHTML    = '';
        document.getElementById('msgrInput').value           = '';
        document.getElementById('msgrInput').style.height    = '';
        document.getElementById('msgrSubject').value         = '';
        document.getElementById('msgrCcField').value         = '';
        document.getElementById('msgrBccField').value        = '';
        document.getElementById('msgrCcRow').style.display   = 'none';
        document.getElementById('msgrBccRow').style.display  = 'none';
        document.getElementById('msgrAttachChips').innerHTML = '';
        pendingAttachments = [];
    }

    function restoreDraft(forEmail) {
        const d = draftMap[forEmail];
        clearComposerContent();
        if (d && draftHasContent(d)) {
            window.switchMsgrChannel(d.channel);
            const rb = document.getElementById('msgrRichBody');
            // Strip any stale sig block from saved draft, then re-append fresh one
            const _tmp = document.createElement('div');
            _tmp.innerHTML = d.body || '';
            _tmp.querySelectorAll('[data-msgr-sig]').forEach(el => el.remove());
            // Strip trailing empty block elements so the separator doesn't accumulate on each restore
            let _last = _tmp.lastElementChild;
            while (_last && _last.textContent.replace(/ /g, '').trim() === '' && !_last.querySelector('img')) {
                _tmp.removeChild(_last);
                _last = _tmp.lastElementChild;
            }
            rb.innerHTML = _tmp.innerHTML
                + (d.channel === 'email' && window.emailSignature
                    ? '<p><br></p><div data-msgr-sig="1">' + window.emailSignature + '</div>'
                    : '');
            document.getElementById('msgrInput').value        = d.text;
            document.getElementById('msgrSubject').value      = d.subject;
            document.getElementById('msgrCcField').value      = d.cc;
            document.getElementById('msgrBccField').value     = d.bcc;
            if (d.ccVisible) {
                document.getElementById('msgrCcRow').style.display  = '';
                document.getElementById('msgrBccRow').style.display = '';
            }
            document.getElementById('msgrAttachChips').innerHTML = d.chipsHTML;
            pendingAttachments = d.attachments.slice();
        } else {
            // No draft — re-trigger channel switch so signature is injected if body is empty
            window.switchMsgrChannel(activeChannel);
        }
    }


    /* ── Chip input helpers ───────────────────────────────────────────── */
    window.msgrAddChip = function(wrapId, inputId, value) {
        value = value.trim();
        if (!value) return;
        const wrap = document.getElementById(wrapId);
        const input = document.getElementById(inputId);
        if (!wrap || !input) return;
        const chip = document.createElement('span');
        chip.className = 'msgr-chip';
        chip.dataset.value = value;
        chip.innerHTML = '<span title="' + escHtml(value) + '">' + escHtml(value) + '</span>'
            + '<button type="button" class="msgr-chip-x" onclick="this.closest(\'.msgr-chip\').remove()" title="Remove">×</button>';
        wrap.insertBefore(chip, input);
        input.value = '';
    };

    window.msgrGetChips = function(wrapId) {
        return Array.from(document.querySelectorAll('#' + wrapId + ' .msgr-chip')).map(c => c.dataset.value);
    };

    window.msgrClearChips = function(wrapId) {
        document.querySelectorAll('#' + wrapId + ' .msgr-chip').forEach(c => c.remove());
    };

    window.msgrChipKeydown = function(e, wrapId, inputId) {
        if (e.key === 'Enter' || e.key === ',' || e.key === 'Tab') {
            if (e.target.value.trim()) { e.preventDefault(); window.msgrAddChip(wrapId, inputId, e.target.value); }
        } else if (e.key === 'Backspace' && !e.target.value) {
            const chips = document.querySelectorAll('#' + wrapId + ' .msgr-chip');
            if (chips.length) chips[chips.length - 1].remove();
        }
    };

    window.msgrChipBlur = function(e, wrapId, inputId) {
        if (e.target.value.trim()) window.msgrAddChip(wrapId, inputId, e.target.value);
    };

    function populateEmailDropdown(emails) {
        msgrClearChips('msgrToChips');
        if (emails.length > 0) msgrAddChip('msgrToChips', 'msgrToInput', emails[0]);
    }

    function populatePhoneDropdown(phones) {
        msgrClearChips('msgrPhoneChips');
        if (phones.length > 0) msgrAddChip('msgrPhoneChips', 'msgrPhoneInput', phones[0]);
    }

    /* ── Switch lead: save outgoing draft, restore incoming draft ─────── */
    const _origSelectLeadInner = window.selectLead;

    window.selectLead = function(email, name, company, mobile) {
        leadEmails = email  ? email.split(',').map(s => s.trim()).filter(s => s.includes('@')) : [];
        leadPhones = mobile ? mobile.split(',').map(s => s.trim()).filter(Boolean) : [];
        const primaryEmail = leadEmails[0] || email;
        const primaryPhone = leadPhones[0] || mobile || '';

        populatePhoneDropdown(leadPhones);

        saveDraft(activeEmail);
        if (_origSelectLeadInner) _origSelectLeadInner(primaryEmail, name, company, primaryPhone);
        if (primaryEmail !== email) {
            document.querySelectorAll('.msgr-lead-item').forEach(el => {
                el.classList.toggle('active', el.dataset.email === email);
            });
        }
        restoreDraft(primaryEmail);
        // Populate email To after restoreDraft so it isn't overwritten
        populateEmailDropdown(leadEmails);
        if (typeof window.markLeadMessagesRead === 'function') window.markLeadMessagesRead(primaryEmail);
    };

    /* ── Reply / Reply All / Forward ─────────────────────────────────── */
    window.msgrHandleReply = function(type, msgId) {
        const m = _threadMsgMap.get(String(msgId));
        if (!m) return;

        // Save whatever is currently in the composer before overwriting it
        saveDraft(activeEmail);

        // Non-email channels: just switch to the right channel and focus the textarea
        if (m.channel !== 'email') {
            window.switchMsgrChannel(m.channel);
            const ta = document.getElementById('msgrInput');
            if (ta) ta.focus();
            return;
        }

        // Always switch to email channel
        window.switchMsgrChannel('email');

        // Subject — strip stacked Re:/Fwd: then re-prefix
        const baseSubj = (m.subject || '').replace(/^(re|fwd?|fw):\s*/i, '').trim();
        document.getElementById('msgrSubject').value =
            type === 'forward' ? ('Fwd: ' + baseSubj) : ('Re: ' + baseSubj);

        // To chips
        msgrClearChips('msgrToChips');
        if (type === 'forward') {
            // Leave To blank — user fills in
            document.getElementById('msgrToInput').focus();
        } else {
            // Reply / Reply All: always reply to the lead
            msgrAddChip('msgrToChips', 'msgrToInput', activeEmail);
        }

        // CC for Reply All
        const ccRow  = document.getElementById('msgrCcRow');
        const bccRow = document.getElementById('msgrBccRow');
        const ccField = document.getElementById('msgrCcField');
        if (type === 'reply_all') {
            let ccArr = []; try { ccArr = JSON.parse(m.cc || '[]'); } catch {}
            let toArr = []; try { toArr = JSON.parse(m.to_addresses || '[]'); } catch {}
            // Include original To recipients (excluding the lead we're already replying to)
            const extraTo = toArr.filter(a => a && a.toLowerCase() !== activeEmail.toLowerCase());
            const allCc   = [...ccArr, ...extraTo].filter(Boolean);
            ccField.value = allCc.join(', ');
            if (allCc.length) {
                ccRow.style.display  = '';
                bccRow.style.display = '';
            }
        } else {
            ccField.value = '';
            ccRow.style.display  = 'none';
            bccRow.style.display = 'none';
        }
        document.getElementById('msgrBccField').value = '';

        // Build quoted body block
        const date   = new Date(m.created_at).toLocaleString();
        const sender = m.direction === 'received' ? activeEmail : (m.sent_by || 'Staff');
        const bodyContent = parseInt(m.is_html)
            ? m.body
            : escHtml(m.body || '').replace(/\n/g, '<br>');

        let quoteBlock;
        if (type === 'forward') {
            quoteBlock = `<br><br><div style="border-top:1px solid #e2e8f0;padding-top:10px;margin-top:6px;font-size:12.5px">
                <div style="color:#94a3b8;margin-bottom:6px;line-height:1.7">
                    --------- Forwarded message ---------<br>
                    <b>From:</b> ${escHtml(sender)}<br>
                    <b>Date:</b> ${escHtml(date)}<br>
                    <b>Subject:</b> ${escHtml(m.subject || '')}<br>
                </div>
                ${bodyContent}
            </div>`;
        } else {
            quoteBlock = `<br><br><blockquote style="border-left:3px solid #cbd5e1;margin:0;padding:3px 10px;color:#64748b;font-size:12.5px">
                <div style="font-size:11px;color:#94a3b8;margin-bottom:4px">On ${escHtml(date)}, ${escHtml(sender)} wrote:</div>
                ${bodyContent}
            </blockquote>`;
        }

        // Inject into rich editor: fresh line → signature → quote
        const rb = document.getElementById('msgrRichBody');
        rb.innerHTML = '<p><br></p>'
            + (window.emailSignature ? '<div data-msgr-sig="1">' + window.emailSignature + '</div>' : '')
            + quoteBlock;

        // Place cursor at the very top (before signature and quote)
        try {
            const range = document.createRange();
            range.setStart(rb.firstChild || rb, 0);
            range.collapse(true);
            const sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
        } catch {}
        rb.focus();
    };

    /* ── CC / BCC toggle ──────────────────────────────────────────────── */
    window.toggleMsgrCcBcc = function() {
        const cc  = document.getElementById('msgrCcRow');
        const bcc = document.getElementById('msgrBccRow');
        const show = cc.style.display === 'none';
        cc.style.display  = show ? '' : 'none';
        bcc.style.display = show ? '' : 'none';
        if (show) document.getElementById('msgrCcField').focus();
    };

    /* ── Rich-text formatting ─────────────────────────────────────────── */
    window.execFmt = function(cmd, val) {
        document.getElementById('msgrRichBody').focus();
        document.execCommand(cmd, false, val || null);
    };
    window.insertMsgrLink = function() {
        const url = prompt('Enter URL:', 'https://');
        if (url) { document.getElementById('msgrRichBody').focus(); document.execCommand('createLink', false, url); }
    };

    /* ── File attachments ─────────────────────────────────────────────── */
    window.handleFileAttach = async function(e) {
        const files = Array.from(e.target.files);
        e.target.value = '';
        for (const file of files) {
            const chipId = 'chip_' + Math.random().toString(36).slice(2);
            const chips  = document.getElementById('msgrAttachChips');
            chips.insertAdjacentHTML('beforeend',
                `<span class="msgr-attach-chip uploading" id="${chipId}">
                    ⏳ <span class="chip-name">${escHtml(file.name)}</span>
                 </span>`);
            const fd = new FormData();
            fd.append('file', file);
            let res;
            try {
                res = await fetch('upload-file.php', { method: 'POST', body: fd });
            } catch (netErr) {
                console.error('[upload] network error:', netErr);
                document.getElementById(chipId)?.remove();
                showNotification('Upload failed — network error', 'error');
                continue;
            }
            const resClone = res.clone();
            let data;
            try {
                data = await res.json();
            } catch (parseErr) {
                const raw = await resClone.text().catch(() => '(unreadable)');
                console.error('[upload] server returned non-JSON (status ' + res.status + '):', raw);
                document.getElementById(chipId)?.remove();
                showNotification('Upload error — unexpected server response (see console)', 'error');
                continue;
            }
            const chip = document.getElementById(chipId);
            if (data.status === 'success') {
                pendingAttachments.push({ token: data.token, name: data.name, size: data.size, mime: data.mime, url: data.url });
                const idx  = pendingAttachments.length - 1;
                const icon = (data.mime||'').startsWith('image/') ? '🖼' : (data.mime === 'application/pdf' ? '📄' : '📎');
                if (chip) chip.outerHTML =
                    `<span class="msgr-attach-chip" id="${chipId}">
                        ${icon} <span class="chip-name">${escHtml(data.name)}</span>
                        <button type="button" onclick="removeAttachment(${idx},'${chipId}')">✕</button>
                     </span>`;
            } else {
                if (chip) chip.remove();
                showNotification(data.message || 'Upload failed', 'error');
            }
        }
    };
    window.removeAttachment = function(idx, chipId) {
        pendingAttachments.splice(idx, 1);
        document.getElementById(chipId)?.remove();
    };

    /* ── SMS char counter ─────────────────────────────────────────────── */
    window.onMsgrInput = function() {
        const ta  = document.getElementById('msgrInput');
        const el  = document.getElementById('msgrSmsCount');
        if (activeChannel === 'sms') {
            const len = ta.value.length;
            el.textContent = len + ' / 160';
            el.className = 'msgr-sms-count' + (len > 160 ? ' over' : len > 130 ? ' warn' : '');
        }
        ta.style.height = '';
        ta.style.height = Math.min(ta.scrollHeight, 120) + 'px';
    };

    /* ── Send ──────────────────────────────────────────────────────────── */
    window.sendMessage = async function() {
        // Free-compose mode (email): derive activeEmail from the first To chip
        if (!activeEmail && activeChannel === 'email') {
            const _ti = document.getElementById('msgrToInput');
            if (_ti?.value.trim()) msgrAddChip('msgrToChips', 'msgrToInput', _ti.value);
            const _chips = msgrGetChips('msgrToChips');
            if (!_chips.length) { showNotification('Enter at least one recipient', 'error'); return; }
            activeEmail = _chips[0];
            convSub.textContent = activeEmail;
        }
        // Free-compose mode (WhatsApp/SMS): use phone number as contact identifier
        if (!activeEmail && (activeChannel === 'whatsapp' || activeChannel === 'sms')) {
            const _pi = document.getElementById('msgrPhoneInput');
            if (_pi?.value.trim()) msgrAddChip('msgrPhoneChips', 'msgrPhoneInput', _pi.value);
            const phones = msgrGetChips('msgrPhoneChips');
            if (!phones.length) { showNotification('Enter a phone number', 'error'); return; }
            activeEmail = phones[0]; // store phone as the contact identifier
            convName.textContent = phones[0];
            convSub.textContent  = activeChannel === 'whatsapp' ? 'WhatsApp' : 'SMS';
            if (thread.style.display === 'none') {
                thread.style.display = 'flex';
                document.getElementById('msgrVResize').classList.add('visible');
            }
        }
        if (!activeEmail) return;
        let body = '', isHtml = 0;
        if (activeChannel === 'email') {
            const rb = document.getElementById('msgrRichBody');
            body = rb.innerHTML.trim();
            isHtml = 1;
            if (body === '' || body === '<br>') { showNotification('Message is empty', 'error'); return; }
        } else {
            body = document.getElementById('msgrInput').value.trim();
            if (!body && pendingAttachments.length === 0) { showNotification('Message or attachment required', 'error'); return; }
        }

        // ── Build base fields shared by all sends ─────────────────────────
        const _buildBaseFd = (toPhone) => {
            const fd = new FormData();
            fd.append('action',    'send_message');
            fd.append('email',     activeEmail);
            fd.append('body',      body);
            fd.append('direction', 'sent');
            fd.append('channel',   activeChannel);
            fd.append('is_html',   isHtml);
            if (toPhone) fd.append('to_phone', toPhone);
            return fd;
        };

        // ── Optimistic clear ──────────────────────────────────────────────
        const _sentEmail = activeEmail;
        delete draftMap[_sentEmail];
        persistDrafts();
        refreshDraftIndicator(_sentEmail);
        if (activeChannel === 'email') {
            const rb = document.getElementById('msgrRichBody');
            rb.innerHTML = window.emailSignature ? '<p><br></p><div data-msgr-sig="1">' + window.emailSignature + '</div>' : '';
            pendingAttachments = [];
            document.getElementById('msgrAttachChips').innerHTML = '';
        } else {
            const ta = document.getElementById('msgrInput');
            ta.value = ''; ta.style.height = '';
        }

        try {
            if (activeChannel === 'email') {
                // Flush any partial text in the chip input, then read chips
                const _toInput = document.getElementById('msgrToInput');
                if (_toInput?.value.trim()) msgrAddChip('msgrToChips', 'msgrToInput', _toInput.value);
                const toList = msgrGetChips('msgrToChips');
                if (!toList.length) { showNotification('Enter at least one recipient', 'error'); return; }
                const ccVal  = document.getElementById('msgrCcField').value.trim();
                const bccVal = document.getElementById('msgrBccField').value.trim();
                const subj   = document.getElementById('msgrSubject').value.trim();
                const ccList = ccVal  ? ccVal.split(',').map(s => s.trim()).filter(Boolean)  : [];
                const bccList= bccVal ? bccVal.split(',').map(s => s.trim()).filter(Boolean) : [];
                const fd = _buildBaseFd(null);
                fd.append('subject',     subj);
                fd.append('to_addresses',JSON.stringify(toList));
                fd.append('to_extra',    JSON.stringify(toList.filter(a => a !== activeEmail)));
                fd.append('cc',          JSON.stringify(ccList));
                fd.append('bcc',         JSON.stringify(bccList));
                fd.append('attachments', JSON.stringify(pendingAttachments));
                const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
                const data = await res.json();
                if (data.status !== 'success') { showNotification(data.message || 'Failed to send', 'error'); return; }
            } else {
                // SMS / WhatsApp — flush partial input then read chips
                const _phoneInput = document.getElementById('msgrPhoneInput');
                if (_phoneInput?.value.trim()) msgrAddChip('msgrPhoneChips', 'msgrPhoneInput', _phoneInput.value);
                const phones = msgrGetChips('msgrPhoneChips');
                if (!phones.length) { showNotification('No phone number selected', 'error'); return; }
                let lastErr = null;
                for (const phone of phones) {
                    const fd = _buildBaseFd(phone);
                    fd.append('attachments', JSON.stringify(pendingAttachments));
                    const res  = await fetch('staff-dashboard.php', { method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd });
                    const data = await res.json();
                    if (data.status !== 'success') lastErr = data.message || 'Failed to send';
                }
                if (lastErr) { showNotification(lastErr, 'error'); return; }
                // Clear attachments after send
                pendingAttachments = [];
                document.getElementById('msgrAttachChips').innerHTML = '';
            }
            loadMessages(true, true);
            // Switch sidebar to Sent (email) or stay in current folder (SMS/WA) so the sent contact is visible
            if (activeChannel === 'email' && _ibxFolder !== 'sent') {
                _ibxFolder = 'sent';
                const sel = document.getElementById('msgrFolderSel');
                if (sel) sel.value = 'sent';
                document.getElementById('msgrEmptyBinBtn').style.display = 'none';
                loadInboxThreads();
            } else {
                refreshLeadsSilent();
            }
            // In free-compose mode, show the thread after sending
            if (thread.style.display === 'none') {
                thread.style.display = 'flex';
                document.getElementById('msgrVResize').classList.add('visible');
            }
        } catch { showNotification('Network error', 'error'); }
    };

    /* ── Thread rendering ─────────────────────────────────────────────── */
    const THREAD_INITIAL = 6; // messages visible before "Show older" collapse
    let _threadExpanded  = false; // whether the user expanded older messages

    function _findQuoteStart(text) {
        const patterns = [
            /^>+\s/m,
            /^-{4,}\s*(?:original|forwarded)\s*(?:message|mail)\s*-{4,}/im,
            /^on .{5,200} wrote:\s*$/im,
            /^from:\s*.+\r?\ndate:\s*.+\r?\nto:\s*/im,
        ];
        let idx = text.length;
        for (const p of patterns) {
            const match = text.match(p);
            if (match && match.index !== undefined && match.index < idx) idx = match.index;
        }
        return idx === text.length ? 0 : idx;
    }

    window.msgrToggleQuote = function(btn, uid) {
        const el = document.getElementById(uid);
        if (!el) return;
        const open = el.style.display !== 'none';
        el.style.display = open ? 'none' : '';
        btn.textContent = open ? 'see more' : 'see less';
        btn.style.color = open ? '' : '#0d6efd';
    };

    function _buildBubbleHtml(m) {
        const pillClass    = { whatsapp:'pill-whatsapp', sms:'pill-sms', email:'pill-email' };
        const channelLabel = { whatsapp:'💬 WhatsApp', sms:'📱 SMS', email:'📧 Email' };
        const _todayStr     = new Date().toDateString();
        const _yesterdayStr = new Date(Date.now() - 86400000).toDateString();

        const dir  = m.direction === 'sent' ? 'sent' : 'received';
        const msgD = new Date((m.created_at || '').replace(' ','T'));
        const dayStr = !isNaN(msgD) ? msgD.toDateString() : null;
        const dayLabel = dayStr === _todayStr ? 'Today'
            : dayStr === _yesterdayStr ? 'Yesterday'
            : msgD.toLocaleDateString([], {weekday:'short', month:'short', day:'numeric', year: msgD.getFullYear() !== new Date().getFullYear() ? 'numeric' : undefined});

        const pill = `<span class="msgr-channel-pill ${pillClass[m.channel]||''}">${channelLabel[m.channel]||m.channel}</span>`;
        const by = (() => {
            if (m.direction === 'sent') return m.sent_by ? ` · ${escHtml(m.sent_by)}` : '';
            const lowerActive = (activeEmail || '').toLowerCase();
            if (m.sent_by && m.sent_by.toLowerCase() !== lowerActive) {
                return ` · <span title="Reply from ${escHtml(m.sent_by)}" style="color:#f59e0b">↩ ${escHtml(m.sent_by)}</span>`;
            }
            return ' · Lead';
        })();
        const statusGlyph = (() => {
            if (m.direction !== 'sent') return '';
            const s = m.delivery_status || 'pending';
            if (s === 'sent')      return '<span class="msgr-status-icon sent" title="Sent">✓</span>';
            if (s === 'delivered') return '<span class="msgr-status-icon delivered" title="Delivered">✓✓</span>';
            if (s === 'failed')    return '<span class="msgr-status-icon failed" title="Failed">⚠</span>';
            if (s === 'log_only')  return '<span class="msgr-status-icon logonly" title="Logged">·</span>';
            return '<span class="msgr-status-icon pending" title="Sending…">…</span>';
        })();

        // Email subject/CC header
        let emailHeader = '';
        if (m.channel === 'email' && (m.subject || m.cc)) {
            let ccParsed = []; try { ccParsed = JSON.parse(m.cc || '[]'); } catch {}
            emailHeader = `<div class="msgr-email-header">
                ${m.subject ? `<div class="eh-subject">${escHtml(m.subject)}</div>` : ''}
                ${ccParsed.length ? `<div class="eh-field">CC: ${escHtml(ccParsed.join(', '))}</div>` : ''}
            </div>`;
        }

        // Body
        let bodyHtml = '';
        if (m.channel === 'email' && parseInt(m.is_html)) {
            bodyHtml = `<div class="msgr-email-body"><iframe class="msgr-email-iframe" data-body="${escHtml(m.body)}" frameborder="0" scrolling="no"></iframe></div>`;
        } else if (m.channel === 'email') {
            const rawBody = m.body || '';
            const qIdx = _findQuoteStart(rawBody);
            if (qIdx > 0 && qIdx < rawBody.length - 10) {
                const uid = 'qt_' + m.message_id;
                bodyHtml = `<div>${escHtml(rawBody.slice(0, qIdx).trimEnd()).replace(/\n/g, '<br>')}</div>
                    <button class="msgr-quote-toggle" onclick="msgrToggleQuote(this,'${uid}')">see more</button>
                    <div id="${uid}" class="msgr-quoted-block" style="display:none">${escHtml(rawBody.slice(qIdx).trim()).replace(/\n/g, '<br>')}</div>`;
            } else {
                bodyHtml = `<div>${escHtml(rawBody).replace(/\n/g, '<br>')}</div>`;
            }
        } else {
            bodyHtml = `<div>${escHtml(m.body || '')}</div>`;
        }

        // Attachments — support images inline for image/* and video files
        let attHtml = '';
        if (m.attachments) {
            let atts = []; try { atts = JSON.parse(m.attachments) || []; } catch {}
            if (atts.length) {
                const chips = atts.map(a => {
                    const mime = a.mime || '';
                    if (mime.startsWith('image/')) {
                        return `<a href="${escHtml(a.url)}" target="_blank" rel="noopener" class="msgr-att-chip msgr-att-image">
                            <img src="${escHtml(a.url)}" alt="${escHtml(a.name)}" style="max-width:220px;max-height:160px;border-radius:6px;display:block">
                            <span>${escHtml(a.name)}</span></a>`;
                    }
                    if (mime.startsWith('video/')) {
                        return `<div class="msgr-att-chip msgr-att-video">
                            <video src="${escHtml(a.url)}" controls style="max-width:260px;max-height:180px;border-radius:6px;display:block"></video>
                            <span>${escHtml(a.name)}</span></div>`;
                    }
                    if (mime.startsWith('audio/')) {
                        return `<div class="msgr-att-chip msgr-att-audio">
                            <audio src="${escHtml(a.url)}" controls style="width:220px"></audio>
                            <span>${escHtml(a.name)}</span></div>`;
                    }
                    const icon = mime === 'application/pdf' ? '📄' : '📎';
                    return `<a href="${escHtml(a.url)}" target="_blank" rel="noopener" class="msgr-att-chip">${icon} <span>${escHtml(a.name)}</span></a>`;
                }).join('');
                attHtml = `<div class="msgr-bubble-attachments">${chips}</div>`;
            }
        }

        const isHtmlEmail = m.channel === 'email' && parseInt(m.is_html);
        const emailCls    = m.channel === 'email' ? ' email' : '';

        // Reply/Forward actions (email: reply/reply-all/forward; WhatsApp/SMS: reply only on received)
        const mid = escHtml(String(m.message_id));
        const icoReply    = `<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/></svg>`;
        const icoReplyAll = `<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="7 17 2 12 7 7"/><polyline points="12 17 7 12 12 7"/><path d="M22 18v-2a4 4 0 0 0-4-4H7"/></svg>`;
        const icoForward  = `<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 17 20 12 15 7"/><path d="M4 18v-2a4 4 0 0 1 4-4h12"/></svg>`;
        let btns = '';
        if (m.channel === 'email') {
            if (m.direction === 'received') {
                btns += `<button class="msgr-msg-action-btn" onclick="msgrHandleReply('reply','${mid}')" title="Reply">${icoReply}</button>`;
                let ccArr = []; try { ccArr = JSON.parse(m.cc || '[]'); } catch {}
                let toArr = []; try { toArr = JSON.parse(m.to_addresses || '[]'); } catch {}
                if (ccArr.length || toArr.length > 1) {
                    btns += `<button class="msgr-msg-action-btn" onclick="msgrHandleReply('reply_all','${mid}')" title="Reply All">${icoReplyAll}</button>`;
                }
            }
            btns += `<button class="msgr-msg-action-btn" onclick="msgrHandleReply('forward','${mid}')" title="Forward">${icoForward}</button>`;
        } else if (m.direction === 'received') {
            btns += `<button class="msgr-msg-action-btn" onclick="msgrHandleReply('reply','${mid}')" title="Reply">${icoReply}</button>`;
        }
        const actionsHtml = btns ? `<div class="msgr-msg-actions">${btns}</div>` : '';

        return { dayStr, dayLabel, html: `<div class="msgr-bubble-wrap ${dir}${emailCls}">
            <div class="msgr-bubble${isHtmlEmail ? ' msgr-bubble--html' : ''}">${emailHeader}${bodyHtml}${attHtml}</div>
            ${actionsHtml}
            <div class="msgr-bubble-meta">${pill}${formatMsgTime(m.created_at)}${by}${statusGlyph}</div>
        </div>` };
    }

    function _hydrateIframes(container) {
        container.querySelectorAll('.msgr-email-iframe[data-body]').forEach(iframe => {
            const htmlBody = iframe.dataset.body;
            // Injected into the iframe: collapses quoted/replied content under a "···" toggle
            const quoteScript = `<script>(function(){
  function run(){
    var b=document.body;if(!b)return;
    var q=b.querySelector('.gmail_quote,.yahoo_quoted,.moz-cite-prefix+*');
    if(!q){var bqs=b.querySelectorAll('blockquote');for(var i=0;i<bqs.length;i++){var p=bqs[i].parentNode;if(p===b||p.parentNode===b){q=bqs[i];break;}}}
    if(!q)return;
    var tgt=q;while(tgt.parentNode&&tgt.parentNode!==b)tgt=tgt.parentNode;
    var els=[],el=tgt;
    while(el){els.push(el);el=el.nextElementSibling;}
    var p=tgt.previousSibling;
    while(p){if(p.nodeType===3&&!p.textContent.trim()){p=p.previousSibling;}else if(p.nodeName==='BR'){els.unshift(p);p=p.previousSibling;}else break;}
    els.forEach(function(e){e.style.display='none';});
    var btn=document.createElement('button');
    btn.textContent='see more';
    btn.style.cssText='cursor:pointer;border:none;background:none;padding:0;font-size:12px;color:#9ca3af;margin:4px 0;display:block';
    var open=false;
    btn.onclick=function(){open=!open;btn.textContent=open?'see less':'see more';btn.style.color=open?'#0d6efd':'#9ca3af';els.forEach(function(e){e.style.display=open?'':'none';});try{window.frameElement.style.height=(document.documentElement.scrollHeight+4)+'px';}catch(e){}};
    tgt.parentNode.insertBefore(btn,tgt);
    try{window.frameElement.style.height=(document.documentElement.scrollHeight+4)+'px';}catch(e){}
  }
  document.readyState==='loading'?document.addEventListener('DOMContentLoaded',run):run();
})();<\/script>`;
            iframe.srcdoc = `<!DOCTYPE html><html><head><meta charset="utf-8"><style>body{margin:8px;font-family:-apple-system,sans-serif;font-size:13px;line-height:1.55;word-wrap:break-word;color:#1e293b}a{color:#0d6efd}img{max-width:100%;height:auto}blockquote{border-left:3px solid #cbd5e1;margin:4px 0 4px 6px;padding:2px 8px;color:#475569}</style></head><body>${htmlBody}${quoteScript}</body></html>`;
            iframe.onload = function() {
                try { this.style.height = (this.contentDocument.documentElement.scrollHeight + 4) + 'px'; } catch {}
            };
        });
    }

    window.msgrExpandOlderMessages = function() {
        _threadExpanded = true;
        const banner = thread.querySelector('.msgr-older-banner');
        if (banner) banner.remove();
        const hidden = thread.querySelectorAll('.msgr-bubble-wrap.msgr-collapsed, .msgr-day-sep.msgr-collapsed');
        hidden.forEach(el => el.classList.remove('msgr-collapsed'));
        _hydrateIframes(thread);
    };

    function renderThread(messages, scrollToBottom = true) {
        const convMsgs = messages.filter(m => m.channel !== 'note');
        if (!convMsgs.length) {
            _threadExpanded = false;
            thread.innerHTML = '<div class="msgr-thread-empty"><svg viewBox="0 0 24 24" fill="none" stroke="rgba(0,0,0,0.15)" stroke-width="1.5" width="48" height="48" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg><span>No messages yet. Send the first one!</span></div>';
            return;
        }
        _threadMsgMap.clear();
        convMsgs.forEach(m => _threadMsgMap.set(String(m.message_id), m));
        const nearBottom     = thread.scrollHeight - thread.scrollTop - thread.clientHeight < 80;
        const savedScrollTop = thread.scrollTop;

        // Build all bubble HTML with day separators
        const rendered = [];
        let _prevDayStr = null;
        for (const m of convMsgs) {
            const { dayStr, dayLabel, html } = _buildBubbleHtml(m);
            if (dayStr && dayStr !== _prevDayStr) {
                _prevDayStr = dayStr;
                rendered.push({ type: 'day', html: `<div class="msgr-day-sep"><span>${dayLabel}</span></div>` });
            }
            rendered.push({ type: 'msg', html });
        }

        // Collapse older items when not expanded and there are more than THREAD_INITIAL
        const msgCount   = rendered.filter(r => r.type === 'msg').length;
        const olderCount = msgCount > THREAD_INITIAL ? msgCount - THREAD_INITIAL : 0;
        const showBanner = olderCount > 0 && !_threadExpanded;

        // Mark collapsed items
        if (showBanner) {
            let visible = 0;
            for (let i = rendered.length - 1; i >= 0; i--) {
                if (rendered[i].type === 'msg') visible++;
                if (visible > THREAD_INITIAL) {
                    rendered[i].collapsed = true;
                }
            }
            // Collapse day separators that precede only collapsed messages
            for (let i = 0; i < rendered.length - 1; i++) {
                if (rendered[i].type === 'day' && rendered[i+1]?.collapsed) rendered[i].collapsed = true;
            }
        }

        let finalHtml = '';
        if (showBanner) {
            finalHtml += `<div class="msgr-older-banner">
                <button onclick="msgrExpandOlderMessages()" class="msgr-older-btn">
                    ▲ Show ${olderCount} older message${olderCount !== 1 ? 's' : ''}
                </button>
            </div>`;
        }
        finalHtml += rendered.map(r => {
            const cls = r.collapsed ? (r.type === 'day' ? ' msgr-day-sep msgr-collapsed' : '') : '';
            if (r.collapsed) {
                return r.html.replace(/^<div class="/, `<div class="msgr-collapsed `);
            }
            return r.html;
        }).join('');

        thread.innerHTML = finalHtml;
        _hydrateIframes(thread);

        if (scrollToBottom || nearBottom) {
            thread.scrollTop = thread.scrollHeight;
        } else {
            thread.scrollTop = savedScrollTop;
        }
    }

    /* ── Misc ──────────────────────────────────────────────────────────── */

    /* ── Note popup ────────────────────────────────────────────────── */
    function positionNotePopup() {
        const popup = document.getElementById('msgrNotePopup');
        const btn   = document.getElementById('msgrNoteBtn');
        if (!popup || !btn) return;
        const btnRect   = btn.getBoundingClientRect();
        const panelRect = panel.getBoundingClientRect();
        // anchor bottom of popup to top of the note button with an 8px gap
        popup.style.bottom = (panelRect.bottom - btnRect.top + 8) + 'px';
        popup.style.right  = (panelRect.right  - btnRect.right)  + 'px';
    }

    function renderNoteList(notes) {
        const list = document.getElementById('msgrNoteList');
        if (!notes.length) {
            list.innerHTML = '<div class="msgr-note-empty">No notes yet.</div>';
            return;
        }
        list.innerHTML = notes.map(n => `
            <div class="msgr-note-item">
                <div class="msgr-note-item-body">${escHtml(n.body)}</div>
                <div class="msgr-note-item-meta">${formatMsgTime(n.created_at)}${n.sent_by ? ' · ' + escHtml(n.sent_by) : ''}</div>
            </div>`).join('');
        list.scrollTop = list.scrollHeight;
    }

    async function loadNotes(email) {
        const fd = new FormData();
        fd.append('action', 'fetch_messages');
        fd.append('email',  email);
        try {
            const r = await fetch('staff-dashboard.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const d = await r.json();
            if (d.status === 'success') {
                renderNoteList((d.messages || []).filter(m => m.channel === 'note'));
            }
        } catch(e) {}
    }

    window.openNotePopup = function() {
        if (!activeEmail) return;
        const li = leadList.querySelector('li[data-email="' + CSS.escape(activeEmail) + '"]');
        const name = li ? (li.dataset.name || activeEmail) : activeEmail;
        document.getElementById('msgrNoteLeadName').textContent = name;
        document.getElementById('msgrNoteText').value = '';
        positionNotePopup();
        document.getElementById('msgrNotePopup').style.display = '';
        document.getElementById('msgrNoteBtn').classList.add('active');
        loadNotes(activeEmail);
        document.getElementById('msgrNoteText').focus();
    };

    window.closeNotePopup = function() {
        const popup = document.getElementById('msgrNotePopup');
        const btn   = document.getElementById('msgrNoteBtn');
        if (popup) popup.style.display = 'none';
        if (btn)   btn.classList.remove('active');
    };

    window.saveNote = async function() {
        const text = (document.getElementById('msgrNoteText').value || '').trim();
        if (!text || !activeEmail) return;
        const saveBtn = document.querySelector('.msgr-note-save-btn');
        saveBtn.disabled = true;
        saveBtn.textContent = 'Saving…';
        try {
            const fd = new FormData();
            fd.append('action',    'send_message');
            fd.append('email',     activeEmail);
            fd.append('body',      text);
            fd.append('channel',   'note');
            fd.append('direction', 'sent');
            const r = await fetch('staff-dashboard.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const d = await r.json();
            if (d.status === 'success') {
                document.getElementById('msgrNoteText').value = '';
                loadNotes(activeEmail); // refresh the note list inside popup
            } else {
                alert(d.message || 'Failed to save note.');
            }
        } catch(e) {
            alert('Network error — note not saved.');
        } finally {
            saveBtn.disabled = false;
            saveBtn.textContent = 'Save note';
        }
    };

    // Close note popup on outside click
    document.addEventListener('click', function(e) {
        const popup = document.getElementById('msgrNotePopup');
        const btn   = document.getElementById('msgrNoteBtn');
        if (popup && popup.style.display !== 'none' && !popup.contains(e.target) && e.target !== btn) {
            closeNotePopup();
        }
    }, true);

    window.handleComposerKey = function(e) {
        if (e.ctrlKey && e.key === 'Enter') { e.preventDefault(); sendMessage(); return; }
        if (activeChannel !== 'email' && e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(); return; }
    };
    function startPoll() {
        pollTimer = setInterval(async () => {
            const imported = await pollImap();
            if (imported > 0) {
                _ibxFolder = 'inbox';
                const _fsel = document.getElementById('msgrFolderSel');
                if (_fsel) _fsel.value = 'inbox';
                document.getElementById('msgrEmptyBinBtn').style.display = 'none';
                loadInboxThreads();
            } else {
                refreshLeadsSilent();
            }
        }, 30000);
    }
    function clearPoll()  { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } }

    window.msgrManualRefresh = async function() {
        if (!activeEmail) return;
        const btn = document.getElementById('msgrRefreshBtn');
        if (btn) { btn.classList.add('spinning'); setTimeout(() => btn.classList.remove('spinning'), 620); }
        await loadMessages(true);
        refreshLeadsSilent();
    };
    // Auto-save draft as user types in composer
    (function() {
        const rb   = document.getElementById('msgrRichBody');
        const subj = document.getElementById('msgrSubject');
        const inp  = document.getElementById('msgrInput');
        if (rb)   rb.addEventListener('input',   () => { if (activeEmail) saveDraft(activeEmail); });
        if (subj) subj.addEventListener('input',  () => { if (activeEmail) saveDraft(activeEmail); });
        if (inp)  inp.addEventListener('input',   () => { if (activeEmail) saveDraft(activeEmail); });
    })();

    function escHtml(str) { return String(str||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
    function formatMsgTime(ts) {
        if (!ts) return '';
        const d = new Date(ts.replace(' ','T'));
        const time = d.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'});
        return d.toDateString()===new Date().toDateString() ? time : d.toLocaleDateString([],{month:'short',day:'numeric'})+' '+time;
    }
})();

/* ── Pane focus (maximize / restore) ────────────────────────────────────────
   Each of the three panes — contacts sidebar, conversation thread, and
   composer — has a small ⛶ button. Clicking it expands that pane to fill
   the full messenger panel. Clicking it again (or clicking another pane's
   button) restores the normal three-pane layout.
──────────────────────────────────────────────────────────────────────────── */
(function () {
    const EXPAND_SVG   = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="13" height="13"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>';
    const COMPRESS_SVG = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="13" height="13"><polyline points="4 14 10 14 10 20"/><polyline points="20 10 14 10 14 4"/><line x1="10" y1="14" x2="3" y2="21"/><line x1="14" y1="10" x2="21" y2="3"/></svg>';

    const PANE_BTN = {
        sidebar:  'msgrSidebarMaxBtn',
        thread:   'msgrThreadMaxBtn',
        composer: 'msgrComposerMaxBtn',
    };
    const PANE_TITLE = {
        sidebar:  'Expand contacts pane',
        thread:   'Expand conversation',
        composer: 'Expand composer',
    };

    let _focusedPane = null;

    function _body() { return document.querySelector('.msgr-body'); }

    function _resetBtn(pane) {
        const btn = document.getElementById(PANE_BTN[pane]);
        if (!btn) return;
        btn.innerHTML = EXPAND_SVG;
        btn.title = PANE_TITLE[pane];
        btn.classList.remove('pane-focused');
    }

    window.msgrTogglePaneFocus = function (pane) {
        const body = _body();
        if (!body) return;
        const prev = _focusedPane;

        // Remove any current focus
        if (prev) {
            body.classList.remove('pane-focus-' + prev);
            _resetBtn(prev);
            _focusedPane = null;
        }

        // If we just toggled off the same pane, stop here (restore done)
        if (prev === pane) return;

        // Focus the new pane
        _focusedPane = pane;
        body.classList.add('pane-focus-' + pane);
        const btn = document.getElementById(PANE_BTN[pane]);
        if (btn) {
            btn.innerHTML = COMPRESS_SVG;
            btn.title = 'Restore 3-pane layout';
            btn.classList.add('pane-focused');
        }
    };

    // Auto-restore when a lead is selected from a maximised sidebar
    const _origSelectLead = window.selectLead;
    if (typeof _origSelectLead === 'function') {
        window.selectLead = function () {
            if (_focusedPane === 'sidebar') window.msgrTogglePaneFocus('sidebar');
            return _origSelectLead.apply(this, arguments);
        };
    }

    // Reset focus when the messenger panel closes
    const _origClose = window.closeMessenger;
    if (typeof _origClose === 'function') {
        window.closeMessenger = function () {
            if (_focusedPane) {
                const b = _body();
                if (b) b.classList.remove('pane-focus-' + _focusedPane);
                _resetBtn(_focusedPane);
                _focusedPane = null;
            }
            return _origClose.apply(this, arguments);
        };
    }
})();

// ── Expandable search bar ──────────────────────────────────────────────────
(function () {
    var si = document.getElementById('msgrSearch');
    if (!si) return;
    var sw = si.closest('.msgr-search-wrap');
    si.addEventListener('focus', function () { sw.classList.add('search-active'); });
    si.addEventListener('blur',  function () { setTimeout(function () { sw.classList.remove('search-active'); }, 150); });
})();

// ── (old three-pane inbox IIFE removed — inbox is now inside messenger) ──
</script>

</body>
</html>