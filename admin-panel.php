<?php
/**
 * Admin Panel - User Management
 * Manage staff users, approve registrations, and system settings
 */

session_start();

require_once 'config.php';
require_once 'db.php';

// ==================== SECURITY LAYER ====================
if (!isLoggedIn() || $_SESSION['role'] !== 'admin') {
    redirect(CRM_URL . '/index.php');
}

$current_admin = $_SESSION['username'] ?? 'Admin';
$message = '';
$error = '';
$import_result = null;

// ==================== CSV IMPORT ====================
function importCSVLeads($db, $file, $defaultAssignedTo = 'Unassigned', $defaultLeadSource = '') {
    $result = ['inserted' => 0, 'skipped' => 0, 'errors' => 0, 'error_details' => [], 'skipped_details' => []];

    $handle = fopen($file, 'r');
    if (!$handle) {
        $result['error_details'][] = 'Cannot open CSV file.';
        return $result;
    }

    $headers = fgetcsv($handle);
    if (!$headers) {
        fclose($handle);
        $result['error_details'][] = 'CSV file is empty or unreadable.';
        return $result;
    }

    $normalizedHeaders = array_map(fn($h) => strtolower(trim(str_replace([' ', '-'], '_', $h))), $headers);

    $aliases = [
        'first_name'        => ['firstname', 'first', 'fname', 'given_name'],
        'last_name'         => ['lastname', 'last', 'lname', 'surname', 'family_name'],
        'company_name'      => ['company', 'organisation', 'organization', 'org'],
        'mobile'            => ['phone', 'phone_number', 'mobile_number', 'cell', 'contact'],
        'email'             => ['email_address', 'mail'],
        'designation'       => ['title', 'job_title', 'position'],
        'interested_in'     => ['interest', 'interested', 'category', 'type'],
        'lead_source'       => ['source'],
        'assigned_to'       => ['assigned', 'assign_to', 'staff'],
        'comments'          => ['comment', 'notes', 'note'],
        'reply_status'      => ['status', 'reply'],
        'show_name'         => ['event', 'show', 'event_name'],
        'company_linkedin'  => ['company_linkedin_url', 'company_li'],
        'personal_linkedin' => ['personal_linkedin_url', 'linkedin', 'li_url'],
        'linkedin_headline' => ['headline', 'li_headline'],
        'amount'            => ['price', 'value', 'deal_value', 'amount_incl_vat', 'amount_excl_vat'],
        'payment_status'    => ['payment', 'paid'],
        'next_followup'     => ['follow_up', 'followup', 'next_follow_up', 'followup_date'],
        'company_website'   => ['website', 'web', 'company_url'],
        'call_attempt'      => ['call_count', 'calls', 'call_attempts'],
        'sumup_custom_link' => ['sumup_link', 'sumup_url', 'payment_link'],
        'whatsapp_count'    => ['whatsapp_count'],
        'email_count'       => ['email_count'],
    ];

    $validDbColumns = $db->getTableColumns('crm_leads');
    $skipColumns = ['lead_id', 'created_at', 'updated_at'];

    $colMap = [];
    foreach ($normalizedHeaders as $i => $header) {
        if (in_array($header, $validDbColumns) && !in_array($header, $skipColumns)) {
            $colMap[$i] = $header;
            continue;
        }
        foreach ($aliases as $dbCol => $aliasList) {
            if (in_array($header, $aliasList)) {
                $colMap[$i] = $dbCol;
                break;
            }
        }
    }

    $emailIdx = array_search('email', $colMap);
    if ($emailIdx === false) {
        fclose($handle);
        $result['error_details'][] = 'CSV must have an "email" column (or alias like "email_address").';
        return $result;
    }

    $interestedInIdx = array_search('interested_in', $colMap);
    $rowNum = 1;

    while (($row = fgetcsv($handle)) !== false) {
        $rowNum++;
        $row = array_pad($row, count($headers), '');

        $email = strtolower(trim($row[$emailIdx] ?? ''));
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $result['errors']++;
            $result['error_details'][] = "Row $rowNum: Invalid or missing email — skipped.";
            continue;
        }

        $interestedIn = ($interestedInIdx !== false) ? trim($row[$interestedInIdx] ?? '') : '';

        // Skip if exact (email + interested_in) duplicate exists
        $existing = $db->fetchOne(
            "SELECT lead_id FROM crm_leads WHERE LOWER(email) = ? AND LOWER(COALESCE(interested_in,'')) = ?",
            [$email, strtolower($interestedIn)]
        );
        if ($existing) {
            $result['skipped']++;
            $result['skipped_details'][] = "Row $rowNum: $email (" . ($interestedIn ?: 'no interest') . ") — duplicate.";
            continue;
        }

        $data = [];
        foreach ($colMap as $csvIdx => $dbCol) {
            $value = trim($row[$csvIdx] ?? '');
            $data[$dbCol] = ($value === '') ? null : $value;
        }

        $data['email'] = $email;
        if (empty($data['assigned_to'])) $data['assigned_to'] = $defaultAssignedTo;
        if (empty($data['lead_source']) && $defaultLeadSource !== '') $data['lead_source'] = $defaultLeadSource;

        $id = $db->insertLead($data);
        if ($id) {
            $result['inserted']++;
        } else {
            $result['errors']++;
            $dbError = $db->getLastError() ?? '';
            if (strpos($dbError, '1062') !== false) {
                $result['error_details'][] = "Row $rowNum: $email — email already exists with different interest (DB unique constraint).";
            } else {
                $result['error_details'][] = "Row $rowNum: $email — insert failed." . ($dbError ? " ($dbError)" : '');
            }
        }
    }

    fclose($handle);
    return $result;
}

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'toggle_revenue_access') {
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

    if ($action === 'approve_user') {
        $user_id = intval($_POST['user_id'] ?? 0);
        $query = "UPDATE crm_users SET is_active = 1 WHERE user_id = ?";
        $stmt = $db->execute($query, [$user_id]);
        
        if ($stmt) {
            $message = '✅ User approved successfully!';
        } else {
            $error = '❌ Failed to approve user.';
        }
    } elseif ($action === 'reject_user') {
        $user_id = intval($_POST['user_id'] ?? 0);
        $query = "DELETE FROM crm_users WHERE user_id = ?";
        $stmt = $db->execute($query, [$user_id]);
        
        if ($stmt) {
            $message = '✅ User registration rejected.';
        } else {
            $error = '❌ Failed to reject user.';
        }
    } elseif ($action === 'deactivate_user') {
        $user_id = intval($_POST['user_id'] ?? 0);
        
        // Prevent deactivating yourself
        if ($user_id == $_SESSION['user_id']) {
            $error = '❌ You cannot deactivate your own account.';
        } else {
            $query = "UPDATE crm_users SET is_active = 0 WHERE user_id = ?";
            $stmt = $db->execute($query, [$user_id]);
            
            if ($stmt) {
                $message = '✅ User deactivated.';
            } else {
                $error = '❌ Failed to deactivate user.';
            }
        }
    } elseif ($action === 'delete_user') {
        $user_id = intval($_POST['user_id'] ?? 0);
        
        if ($user_id == $_SESSION['user_id']) {
            $error = '❌ You cannot delete your own account.';
        } else {
            $query = "DELETE FROM crm_users WHERE user_id = ?";
            $stmt = $db->execute($query, [$user_id]);
            
            if ($stmt) {
                $message = '✅ User deleted.';
            } else {
                $error = '❌ Failed to delete user.';
            }
        }
    } elseif ($action === 'import_csv') {
        if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            $error = '❌ No file uploaded or upload error. Please select a valid CSV file.';
        } else {
            $mimeOk = in_array($_FILES['csv_file']['type'], ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream']);
            $extOk  = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION)) === 'csv';
            if (!$mimeOk && !$extOk) {
                $error = '❌ Only CSV files are allowed.';
            } else {
                $assignTo   = trim($_POST['assign_to']   ?? 'Unassigned');
                $leadSource = trim($_POST['lead_source'] ?? '');
                $import_result = importCSVLeads($db, $_FILES['csv_file']['tmp_name'], $assignTo, $leadSource);
                $message = "✅ Import complete: {$import_result['inserted']} inserted, {$import_result['skipped']} skipped, {$import_result['errors']} errors.";
            }
        }
    }
}

// Fetch users
$pending_users = [];
$active_staff = $db->fetchAll("SELECT * FROM crm_users WHERE role IN ('Staff','admin') ORDER BY created_at DESC");
$total_users = $db->fetchAll("SELECT COUNT(*) as count FROM crm_users")[0]['count'] ?? 0;

// Get system stats
$stats = $db->fetchAll("
    SELECT 
        (SELECT COUNT(*) FROM crm_leads) as total_leads,
        (SELECT COUNT(*) FROM crm_users WHERE is_active = 1 AND role = 'staff') as active_staff,
        (SELECT COUNT(*) FROM crm_users WHERE is_active = 0) as pending_approvals,
        (SELECT COUNT(*) FROM crm_leads WHERE meeting_booked = 1) as meetings_booked
")[0] ?? [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Panel - B2B Growth Expo CRM</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f8f9fa;
            color: #333;
        }

        .navbar {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 15px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
        }

        .navbar h1 {
            font-size: 24px;
            font-weight: 700;
        }

        .navbar .user-info {
            display: flex;
            align-items: center;
            gap: 20px;
        }

        .navbar .user-name {
            font-size: 14px;
            opacity: 0.9;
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

        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 40px 20px;
        }

        .header {
            margin-bottom: 40px;
        }

        .header h2 {
            font-size: 32px;
            margin-bottom: 10px;
        }

        .header p {
            color: #666;
            font-size: 14px;
        }

        .message {
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            border-left: 4px solid;
        }

        .message.success {
            background: #d4edda;
            color: #155724;
            border-left-color: #10b981;
        }

        .message.error {
            background: #f8d7da;
            color: #721c24;
            border-left-color: #ef4444;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
        }

        .stat-card {
            background: linear-gradient(135deg, #ecfdf5 0%, #d1fae5 100%);
            border-radius: 8px;
            padding: 25px;
            box-shadow: 0 6px 18px rgba(15, 23, 42, 0.12);
            border-left: 4px solid #059669;
            color: #064e3b;
        }

        .stat-card.warning {
            border-left-color: #fbbf24;
        }

        .stat-card-label {
            font-size: 12px;
            color: #065f46;
            text-transform: uppercase;
            font-weight: 700;
            margin-bottom: 8px;
            letter-spacing: 0.08em;
        }

        .stat-card-value {
            font-size: 34px;
            font-weight: 800;
            color: #064e3b;
        }

        .card {
            background: white;
            border-radius: 8px;
            padding: 30px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
            margin-bottom: 30px;
        }

        .card h3 {
            margin-bottom: 20px;
            color: #333;
            font-size: 18px;
            border-bottom: 2px solid #f0f0f0;
            padding-bottom: 10px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        table th {
            text-align: left;
            padding: 12px;
            background: #f8f9fa;
            border-bottom: 2px solid #e5e7eb;
            font-weight: 600;
            font-size: 13px;
            color: #666;
        }

        table td {
            padding: 12px;
            border-bottom: 1px solid #e5e7eb;
            font-size: 13px;
        }

        table tr:hover {
            background: #f8f9fa;
        }

        .status-badge {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 600;
        }

        .status-badge.active {
            background: #d4edda;
            color: #155724;
        }

        .status-badge.pending {
            background: #fff3cd;
            color: #997404;
        }

        .role-badge {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 600;
            background: #dbeafe;
            color: #1e40af;
        }

        .role-badge.admin {
            background: #fecaca;
            color: #991b1b;
        }

        .action-buttons {
            display: flex;
            gap: 8px;
        }

        .btn-small {
            padding: 6px 12px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 11px;
            font-weight: 600;
            transition: all 0.2s ease;
        }

        .btn-approve {
            background: #10b981;
            color: white;
        }

        .btn-approve:hover {
            background: #059669;
        }

        .btn-reject {
            background: #ef4444;
            color: white;
        }

        .btn-reject:hover {
            background: #dc2626;
        }

        .btn-deactivate {
            background: #fbbf24;
            color: #333;
        }

        .btn-deactivate:hover {
            background: #f59e0b;
        }

        .btn-delete {
            background: #ef4444;
            color: white;
        }

        .btn-delete:hover {
            background: #dc2626;
        }

        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: #999;
        }

        .empty-icon {
            font-size: 48px;
            margin-bottom: 10px;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .action-buttons {
                flex-direction: column;
            }

            .btn-small {
                width: 100%;
            }

            table {
                font-size: 12px;
            }

            table th, table td {
                padding: 8px;
            }
        }
    </style>
</head>
<body>
    <!-- Navigation Bar -->
    <div class="navbar">
        <h1>⚙️ CRM Admin Panel</h1>
        <div class="user-info">
            <div class="user-name">👤 <?php echo htmlspecialchars($current_admin); ?> (Admin)</div>
            <button class="logout-btn" onclick="logout()">Logout</button>
        </div>
    </div>

    <!-- Main Container -->
    <div class="container">
        <!-- Header -->
        <div class="header">
            <h2>System Administration</h2>
            <p>Manage users, approve staff registrations, and view system statistics</p>
        </div>

        <!-- Messages -->
        <?php if (!empty($message)): ?>
            <div class="message success"><?php echo $message; ?></div>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
            <div class="message error"><?php echo $error; ?></div>
        <?php endif; ?>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-card-label">📊 Total Leads</div>
                <div class="stat-card-value"><?php echo $stats['total_leads'] ?? 0; ?></div>
            </div>

            <div class="stat-card">
                <div class="stat-card-label">👥 Active Staff</div>
                <div class="stat-card-value"><?php echo $stats['active_staff'] ?? 0; ?></div>
            </div>

            <div class="stat-card warning">
                <div class="stat-card-label">⏳ Pending Approvals</div>
                <div class="stat-card-value"><?php echo $stats['pending_approvals'] ?? 0; ?></div>
            </div>

            <div class="stat-card">
                <div class="stat-card-label">📅 Meetings Booked</div>
                <div class="stat-card-value"><?php echo $stats['meetings_booked'] ?? 0; ?></div>
            </div>
        </div>

        <!-- Pending Approvals -->
        <div class="card">
            <h3>⏳ Pending Staff Registrations</h3>

            <?php if (empty($pending_users)): ?>
                <div class="empty-state">
                    <div class="empty-icon">✅</div>
                    <p>No pending approvals. All staff registrations are processed!</p>
                </div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Username</th>
                            <th>Email</th>
                            <th>Applied</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending_users as $user): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($user['username']); ?></strong></td>
                                <td><?php echo htmlspecialchars($user['email']); ?></td>
                                <td><?php echo formatDate($user['created_at'], 'M d, Y'); ?></td>
                                <td>
                                    <div class="action-buttons">
                                        <form method="POST" style="display: inline;">
                                            <input type="hidden" name="action" value="approve_user">
                                            <input type="hidden" name="user_id" value="<?php echo $user['user_id']; ?>">
                                            <button type="submit" class="btn-small btn-approve" onclick="return confirm('Approve this user?')">
                                                ✓ Approve
                                            </button>
                                        </form>

                                        <form method="POST" style="display: inline;">
                                            <input type="hidden" name="action" value="reject_user">
                                            <input type="hidden" name="user_id" value="<?php echo $user['user_id']; ?>">
                                            <button type="submit" class="btn-small btn-reject" onclick="return confirm('Reject this registration?')">
                                                ✗ Reject
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Active Staff -->
        <div class="card">
            <h3>👥 Active Staff Members</h3>

            <?php if (empty($active_staff)): ?>
                <div class="empty-state">
                    <div class="empty-icon">👤</div>
                    <p>No active staff members. Use the registration form to add staff.</p>
                </div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Joined</th>
                            <th>Revenue Access</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($active_staff as $user): ?>
                            <?php $uid = $user['id']; $isAdmin = $user['email'] === 'admin@b2bgrowthexpo.com'; ?>
                            <tr>
                                <td><?php echo htmlspecialchars($user['email']); ?></td>
                                <td>
                                    <span class="role-badge <?php echo $user['role'] === 'admin' ? 'admin' : ''; ?>">
                                        <?php echo ucfirst($user['role']); ?>
                                    </span>
                                </td>
                                <td><?php echo formatDate($user['created_at'], 'M d, Y'); ?></td>
                                <td>
                                    <?php if ($isAdmin): ?>
                                        <span style="font-size:12px;color:#15803d;font-weight:600;">Always On</span>
                                    <?php else: ?>
                                        <button type="button"
                                            class="revenue-toggle"
                                            data-uid="<?php echo $uid; ?>"
                                            data-state="<?php echo $user['can_see_revenue'] ? '1' : '0'; ?>"
                                            style="border:none;cursor:pointer;border-radius:999px;width:44px;height:24px;transition:background .2s;background:<?php echo $user['can_see_revenue'] ? '#15803d' : '#d1d5db'; ?>;position:relative;"
                                            title="Toggle revenue visibility">
                                            <span style="position:absolute;top:3px;width:18px;height:18px;border-radius:50%;background:#fff;transition:left .2s;left:<?php echo $user['can_see_revenue'] ? '23px' : '3px'; ?>;"></span>
                                        </button>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="action-buttons">
                                        <?php if ($uid != ($_SESSION['user_id'] ?? 0)): ?>
                                            <form method="POST" style="display: inline;">
                                                <input type="hidden" name="action" value="delete_user">
                                                <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                                                <button type="submit" class="btn-small btn-delete" onclick="return confirm('Delete this user? This cannot be undone!')">
                                                    Delete
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span style="color: #999; font-size: 11px;">You</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- CSV Import -->
        <div class="card" style="border-left: 4px solid #10b981;">
            <h3 style="margin-bottom:18px;">📥 Import Leads from CSV</h3>

            <?php if ($import_result): ?>
                <div style="background:<?php echo $import_result['errors'] > 0 ? '#fff7ed' : '#f0fdf4'; ?>;border:1px solid <?php echo $import_result['errors'] > 0 ? '#fdba74' : '#86efac'; ?>;border-radius:8px;padding:16px;margin-bottom:20px;">
                    <div style="display:flex;gap:24px;flex-wrap:wrap;margin-bottom:12px;">
                        <span style="font-size:18px;font-weight:700;color:#16a34a;">✅ <?php echo $import_result['inserted']; ?> Inserted</span>
                        <span style="font-size:18px;font-weight:700;color:#ca8a04;">⏭ <?php echo $import_result['skipped']; ?> Skipped</span>
                        <span style="font-size:18px;font-weight:700;color:#dc2626;">❌ <?php echo $import_result['errors']; ?> Errors</span>
                    </div>
                    <?php if (!empty($import_result['error_details'])): ?>
                        <p style="font-weight:600;color:#dc2626;margin-bottom:6px;">Errors:</p>
                        <ul style="margin:0 0 10px 18px;color:#dc2626;font-size:13px;">
                            <?php foreach (array_slice($import_result['error_details'], 0, 10) as $e): ?>
                                <li><?php echo htmlspecialchars($e); ?></li>
                            <?php endforeach; ?>
                            <?php if (count($import_result['error_details']) > 10): ?>
                                <li>…and <?php echo count($import_result['error_details']) - 10; ?> more.</li>
                            <?php endif; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (!empty($import_result['skipped_details'])): ?>
                        <details style="font-size:13px;color:#92400e;">
                            <summary style="cursor:pointer;font-weight:600;">Show skipped rows (<?php echo count($import_result['skipped_details']); ?>)</summary>
                            <ul style="margin:6px 0 0 18px;">
                                <?php foreach (array_slice($import_result['skipped_details'], 0, 20) as $s): ?>
                                    <li><?php echo htmlspecialchars($s); ?></li>
                                <?php endforeach; ?>
                                <?php if (count($import_result['skipped_details']) > 20): ?>
                                    <li>…and <?php echo count($import_result['skipped_details']) - 20; ?> more.</li>
                                <?php endif; ?>
                            </ul>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="import_csv">

                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-bottom:16px;">
                    <div>
                        <label style="display:block;font-size:13px;font-weight:600;color:#374151;margin-bottom:6px;">CSV File <span style="color:#dc2626;">*</span></label>
                        <input type="file" name="csv_file" accept=".csv,text/csv" required
                               style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;background:#fff;">
                    </div>
                    <div>
                        <label style="display:block;font-size:13px;font-weight:600;color:#374151;margin-bottom:6px;">Assign To (default)</label>
                        <select name="assign_to" style="width:100%;padding:9px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;background:#fff;">
                            <option value="Unassigned">Unassigned</option>
                            <?php foreach ($active_staff as $u): ?>
                                <option value="<?php echo htmlspecialchars($u['username']); ?>"><?php echo htmlspecialchars($u['username']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="display:block;font-size:13px;font-weight:600;color:#374151;margin-bottom:6px;">Lead Source (default)</label>
                        <input type="text" name="lead_source" placeholder="e.g. LinkedIn, Event, Referral"
                               style="width:100%;padding:9px;border:1px solid #d1d5db;border-radius:6px;font-size:13px;">
                    </div>
                </div>

                <button type="submit" style="background:#10b981;color:#fff;border:none;padding:10px 24px;border-radius:6px;font-size:14px;font-weight:600;cursor:pointer;">
                    📥 Import CSV
                </button>
            </form>

            <details style="margin-top:20px;font-size:13px;color:#6b7280;">
                <summary style="cursor:pointer;font-weight:600;color:#374151;">📋 CSV Format / Column Guide</summary>
                <div style="margin-top:10px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;padding:14px;overflow-x:auto;">
                    <p style="margin-bottom:8px;">The first row must be a header. Recognised column names (case-insensitive):</p>
                    <table style="border-collapse:collapse;font-size:12px;min-width:480px;">
                        <thead><tr style="background:#e5e7eb;">
                            <th style="padding:5px 10px;text-align:left;border:1px solid #d1d5db;">CSV Header</th>
                            <th style="padding:5px 10px;text-align:left;border:1px solid #d1d5db;">Maps To</th>
                            <th style="padding:5px 10px;text-align:left;border:1px solid #d1d5db;">Notes</th>
                        </tr></thead>
                        <tbody>
                            <?php
                            $colGuide = [
                                ['email / email_address',       'email',            'Required. Duplicates checked against this + Interested In'],
                                ['first_name / fname',          'first_name',       ''],
                                ['last_name / lname',           'last_name',        ''],
                                ['company / company_name',      'company_name',     ''],
                                ['mobile / phone',              'mobile',           ''],
                                ['designation / job_title',     'designation',      ''],
                                ['interested_in / interest',    'interested_in',    'Used for duplicate detection'],
                                ['lead_source / source',        'lead_source',      'Overridden by form default if blank'],
                                ['assigned_to / staff',         'assigned_to',      'Overridden by form default if blank'],
                                ['show_name / event',           'show_name',        ''],
                                ['reply_status / status',       'reply_status',     ''],
                                ['comments / notes',            'comments',         ''],
                                ['amount / price',              'amount',           ''],
                                ['payment_status / payment',    'payment_status',   ''],
                                ['company_linkedin',            'company_linkedin', ''],
                                ['personal_linkedin / linkedin','personal_linkedin',''],
                                ['company_website / website',   'company_website',  ''],
                                ['next_followup / followup',    'next_followup',    'Date: YYYY-MM-DD'],
                            ];
                            foreach ($colGuide as $g):
                                $bg = $g[2] !== '' ? '#fffbeb' : '';
                            ?>
                            <tr style="background:<?php echo $bg; ?>">
                                <td style="padding:4px 10px;border:1px solid #e5e7eb;font-family:monospace;"><?php echo $g[0]; ?></td>
                                <td style="padding:4px 10px;border:1px solid #e5e7eb;font-family:monospace;color:#6d28d9;"><?php echo $g[1]; ?></td>
                                <td style="padding:4px 10px;border:1px solid #e5e7eb;color:#6b7280;"><?php echo $g[2]; ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p style="margin-top:10px;color:#dc2626;">Any other column that exactly matches a database field name will also be imported automatically.</p>
                </div>
            </details>
        </div>

        <!-- System Info -->
        <div class="card" style="background: #f8f9fa; border-left: 4px solid #667eea;">
            <h3>ℹ️ System Information</h3>
            
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px;">
                <div>
                    <strong>CRM Version:</strong> 1.0.0
                </div>
                <div>
                    <strong>Environment:</strong> <?php echo APP_ENV; ?>
                </div>
                <div>
                    <strong>PHP Version:</strong> <?php echo phpversion(); ?>
                </div>
                <div>
                    <strong>Total Users:</strong> <?php echo $total_users; ?>
                </div>
            </div>

            <div style="margin-top: 20px; padding-top: 20px; border-top: 1px solid #e5e7eb;">
                <p style="font-size: 12px; color: #666;">
                    📞 For support or system issues, contact the development team.
                </p>
            </div>
        </div>
    </div>

    <script>
        function logout() {
            if (confirm('Are you sure you want to logout?')) {
                window.location.href = '<?php echo CRM_URL; ?>/logout.php';
            }
        }

        // Revenue access toggles
        document.querySelectorAll('.revenue-toggle').forEach(btn => {
            btn.addEventListener('click', async () => {
                const uid = btn.dataset.uid;
                const current = btn.dataset.state === '1';
                const thumb = btn.querySelector('span');

                // Optimistic UI
                const newState = !current;
                btn.style.background = newState ? '#15803d' : '#d1d5db';
                thumb.style.left = newState ? '23px' : '3px';
                btn.dataset.state = newState ? '1' : '0';

                try {
                    const fd = new FormData();
                    fd.append('action', 'toggle_revenue_access');
                    fd.append('user_id', uid);
                    const res = await fetch('admin-panel.php', { method: 'POST', body: fd });
                    const json = await res.json();
                    if (json.status !== 'success') throw new Error();
                } catch {
                    // Revert on failure
                    btn.style.background = current ? '#15803d' : '#d1d5db';
                    thumb.style.left = current ? '23px' : '3px';
                    btn.dataset.state = current ? '1' : '0';
                    alert('Failed to update revenue access. Please try again.');
                }
            });
        });
    </script>
</body>
</html>
