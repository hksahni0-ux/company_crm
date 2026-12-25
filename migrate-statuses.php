<?php
/**
 * Database Migration Script - Normalize Lead Statuses
 * 
 * This script normalizes legacy status values in the crm_leads table to canonical status names:
 * - 'contact initiated' -> 'discussion in progress'
 * - 'happy to proceed' -> 'quotation sent'
 * - 'confirmed' -> 'deal confirmed'
 * - Ensures all statuses are lowercase and trimmed
 * 
 * RUN ONLY ONCE - This modifies the database permanently
 * 
 * Usage: Access via browser or CLI:
 *   php migrate-statuses.php
 * 
 * SECURITY: Only accessible from localhost (127.0.0.1) - modify $allowed_ips to change
 */

// Restrict access to localhost only
$allowed_ips = ['127.0.0.1', '::1'];
$current_ip = $_SERVER['REMOTE_ADDR'] ?? '';

if (!in_array($current_ip, $allowed_ips)) {
    http_response_code(403);
    die('Access denied. This script can only be run from localhost. Your IP: ' . htmlspecialchars($current_ip));
}

// Require database configuration
require_once 'config.php';
require_once 'db.php';

// Start output
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Lead Status Migration - CRM</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; background: #f5f5f5; }
        .container { max-width: 900px; margin: 0 auto; background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        h1 { color: #333; border-bottom: 2px solid #667eea; padding-bottom: 10px; }
        .info { background: #e3f2fd; border-left: 4px solid #2196f3; padding: 15px; margin: 20px 0; border-radius: 4px; }
        .warning { background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; margin: 20px 0; border-radius: 4px; }
        .success { background: #d4edda; border-left: 4px solid #28a745; padding: 15px; margin: 20px 0; border-radius: 4px; }
        .error { background: #f8d7da; border-left: 4px solid #dc3545; padding: 15px; margin: 20px 0; border-radius: 4px; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin: 20px 0; }
        .stat-card { background: #f9f9f9; padding: 15px; border: 1px solid #ddd; border-radius: 4px; }
        .stat-card h3 { margin: 0 0 10px 0; color: #333; }
        .stat-value { font-size: 24px; font-weight: bold; color: #667eea; }
        .status-mapping { margin: 20px 0; }
        .status-mapping table { width: 100%; border-collapse: collapse; }
        .status-mapping th, .status-mapping td { padding: 10px; text-align: left; border-bottom: 1px solid #ddd; }
        .status-mapping th { background: #f5f5f5; font-weight: bold; }
        .status-mapping tr:hover { background: #f9f9f9; }
        .old-status { color: #dc3545; font-weight: bold; }
        .new-status { color: #28a745; font-weight: bold; }
        .button-group { margin: 20px 0; }
        button { padding: 10px 20px; font-size: 14px; border: none; border-radius: 4px; cursor: pointer; margin-right: 10px; }
        .btn-primary { background: #667eea; color: white; }
        .btn-primary:hover { background: #5568d3; }
        .btn-secondary { background: #6c757d; color: white; }
        .btn-secondary:hover { background: #5a6268; }
        .btn-danger { background: #dc3545; color: white; }
        .btn-danger:hover { background: #c82333; }
        .migration-log { background: #f5f5f5; border: 1px solid #ddd; border-radius: 4px; padding: 15px; margin: 20px 0; max-height: 400px; overflow-y: auto; font-family: monospace; font-size: 12px; }
        .log-line { margin: 3px 0; padding: 3px 0; }
        .log-success { color: #28a745; }
        .log-warning { color: #ffc107; }
        .log-error { color: #dc3545; }
    </style>
</head>
<body>
    <div class="container">
        <h1>🔄 Lead Status Migration Tool</h1>
        
        <div class="info">
            <strong>ℹ️ Information:</strong> This tool normalizes legacy status values in your CRM database to the new canonical status names.
        </div>

        <?php
        global $db;

        // Check database connection
        if (!$db) {
            echo '<div class="error"><strong>❌ Error:</strong> Could not connect to database. Check your configuration.</div>';
            die();
        }

        // Define status migration mappings
        $statusMappings = [
            'contact initiated' => 'discussion in progress',
            'happy to proceed' => 'quotation sent',
            'confirmed' => 'deal confirmed',
            // Legacy variants
            'followup' => 'followup initiated',
            'followupInitiated' => 'followup initiated',
            'discussionInProgress' => 'discussion in progress',
            'quotationSent' => 'quotation sent',
            'dealConfirmed' => 'deal confirmed',
            'notInterested' => 'not interested',
            'duplicateEntry' => 'duplicate entry'
        ];

        $action = $_POST['action'] ?? ($_GET['action'] ?? null);

        if ($action === 'preview') {
            // Preview migration - show what would be changed
            echo '<h2>📋 Migration Preview</h2>';
            
            $stats = ['total_records' => 0, 'would_change' => 0, 'changes_by_status' => []];
            $preview_results = [];

            try {
                // Count total records
                $totalResult = $db->fetchOne("SELECT COUNT(*) as count FROM crm_leads");
                $stats['total_records'] = intval($totalResult['count']);

                // Check each mapping
                foreach ($statusMappings as $old => $new) {
                    $query = "SELECT COUNT(*) as count FROM crm_leads WHERE LOWER(TRIM(COALESCE(reply_status, ''))) = ?";
                    $result = $db->fetchOne($query, [strtolower($old)]);
                    $count = intval($result['count']);
                    
                    if ($count > 0) {
                        $stats['would_change'] += $count;
                        $stats['changes_by_status'][$old] = ['count' => $count, 'to' => $new];
                    }
                }

                // Display preview
                echo '<div class="stats">';
                echo '<div class="stat-card">';
                echo '<h3>Total Records</h3>';
                echo '<div class="stat-value">' . $stats['total_records'] . '</div>';
                echo '</div>';
                echo '<div class="stat-card">';
                echo '<h3>Records to Migrate</h3>';
                echo '<div class="stat-value">' . $stats['would_change'] . '</div>';
                echo '</div>';
                echo '<div class="stat-card">';
                echo '<h3>Percentage</h3>';
                $percentage = $stats['total_records'] > 0 ? round(($stats['would_change'] / $stats['total_records']) * 100, 1) : 0;
                echo '<div class="stat-value">' . $percentage . '%</div>';
                echo '</div>';
                echo '</div>';

                if (!empty($stats['changes_by_status'])) {
                    echo '<div class="status-mapping">';
                    echo '<h3>Status Changes Breakdown:</h3>';
                    echo '<table>';
                    echo '<thead><tr><th>Current Status</th><th>New Status</th><th>Count</th></tr></thead>';
                    echo '<tbody>';
                    foreach ($stats['changes_by_status'] as $old => $info) {
                        echo '<tr>';
                        echo '<td class="old-status">' . htmlspecialchars($old) . '</td>';
                        echo '<td class="new-status">' . htmlspecialchars($info['to']) . '</td>';
                        echo '<td>' . $info['count'] . '</td>';
                        echo '</tr>';
                    }
                    echo '</tbody>';
                    echo '</table>';
                    echo '</div>';
                } else {
                    echo '<div class="success">✅ No legacy statuses found - database is already normalized!</div>';
                }

                echo '<div class="button-group">';
                if ($stats['would_change'] > 0) {
                    echo '<form method="POST" style="display: inline;">';
                    echo '<button type="submit" name="action" value="execute" class="btn-primary">Execute Migration</button>';
                    echo '</form>';
                }
                echo '<form method="POST" style="display: inline;">';
                echo '<button type="submit" class="btn-secondary">Back</button>';
                echo '</form>';
                echo '</div>';

            } catch (Exception $e) {
                echo '<div class="error"><strong>❌ Error:</strong> ' . htmlspecialchars($e->getMessage()) . '</div>';
            }

        } elseif ($action === 'execute') {
            // Execute migration
            echo '<h2>⚙️ Executing Migration...</h2>';
            echo '<div class="migration-log" id="migrationLog">';

            $migrationLog = [];
            $totalChanged = 0;
            $errors = [];

            try {
                // Start transaction
                $db->query("START TRANSACTION");
                $migrationLog[] = ['type' => 'info', 'message' => 'Transaction started'];

                foreach ($statusMappings as $old => $new) {
                    $oldLower = strtolower($old);
                    $newLower = strtolower($new);

                    try {
                        $query = "UPDATE crm_leads SET reply_status = ? WHERE LOWER(TRIM(COALESCE(reply_status, ''))) = ?";
                        $result = $db->query($query, [$newLower, $oldLower]);
                        
                        // Get affected rows count
                        $selectQuery = "SELECT COUNT(*) as count FROM crm_leads WHERE reply_status = ?";
                        $countResult = $db->fetchOne($selectQuery, [$newLower]);
                        
                        $migrationLog[] = ['type' => 'success', 'message' => "Updated: '$old' → '$new'"];
                        $totalChanged += 1;
                    } catch (Exception $e) {
                        $migrationLog[] = ['type' => 'error', 'message' => "Failed to update '$old': " . $e->getMessage()];
                        $errors[] = $e->getMessage();
                    }
                }

                // Normalize remaining records - ensure all are lowercase and trimmed
                try {
                    $db->query("UPDATE crm_leads SET reply_status = LOWER(TRIM(COALESCE(reply_status, ''))) WHERE reply_status IS NOT NULL AND reply_status != ''");
                    $migrationLog[] = ['type' => 'success', 'message' => 'Normalized all status values (lowercase and trimmed)'];
                } catch (Exception $e) {
                    $migrationLog[] = ['type' => 'warning', 'message' => 'Could not normalize casing: ' . $e->getMessage()];
                }

                if (empty($errors)) {
                    $db->query("COMMIT");
                    $migrationLog[] = ['type' => 'success', 'message' => 'Transaction committed successfully'];
                } else {
                    $db->query("ROLLBACK");
                    $migrationLog[] = ['type' => 'error', 'message' => 'Transaction rolled back due to errors'];
                }

            } catch (Exception $e) {
                $db->query("ROLLBACK");
                $migrationLog[] = ['type' => 'error', 'message' => 'Critical error: ' . $e->getMessage()];
                $errors[] = $e->getMessage();
            }

            // Display migration log
            foreach ($migrationLog as $log) {
                $class = 'log-' . $log['type'];
                $icon = $log['type'] === 'error' ? '❌' : ($log['type'] === 'warning' ? '⚠️' : '✅');
                echo '<div class="log-line ' . $class . '">' . $icon . ' ' . htmlspecialchars($log['message']) . '</div>';
            }
            echo '</div>';

            if (empty($errors)) {
                echo '<div class="success"><strong>✅ Migration Completed Successfully!</strong> All legacy statuses have been normalized to canonical values.</div>';
            } else {
                echo '<div class="error"><strong>❌ Migration Completed with Errors:</strong><br>';
                foreach ($errors as $error) {
                    echo '• ' . htmlspecialchars($error) . '<br>';
                }
                echo '</div>';
            }

            echo '<div class="button-group">';
            echo '<form method="POST" style="display: inline;">';
            echo '<button type="submit" class="btn-secondary">Run Again</button>';
            echo '</form>';
            echo '</div>';

        } else {
            // Main menu
            echo '<h2>Status Migration Options</h2>';
            
            echo '<div class="warning">';
            echo '<strong>⚠️ Warning:</strong> This operation will modify your database permanently. Please ensure you have a backup before proceeding.';
            echo '</div>';

            echo '<div class="status-mapping">';
            echo '<h3>Planned Status Migrations:</h3>';
            echo '<table>';
            echo '<thead><tr><th>Old Status</th><th>New Status</th><th>Reason</th></tr></thead>';
            echo '<tbody>';
            echo '<tr><td class="old-status">contact initiated</td><td class="new-status">discussion in progress</td><td>Renamed for clarity</td></tr>';
            echo '<tr><td class="old-status">happy to proceed</td><td class="new-status">quotation sent</td><td>Renamed for accuracy</td></tr>';
            echo '<tr><td class="old-status">confirmed</td><td class="new-status">deal confirmed</td><td>Disambiguate from order confirmations</td></tr>';
            echo '</tbody>';
            echo '</table>';
            echo '</div>';

            echo '<div class="button-group">';
            echo '<form method="POST" style="display: inline;">';
            echo '<button type="submit" name="action" value="preview" class="btn-primary">Preview Migration</button>';
            echo '</form>';
            echo '</div>';

            echo '<div class="info">';
            echo '<strong>ℹ️ Steps:</strong><br>';
            echo '1. Click "Preview Migration" to see what will be changed<br>';
            echo '2. Review the breakdown of changes<br>';
            echo '3. Click "Execute Migration" to apply the changes<br>';
            echo '4. Once complete, you can verify the changes in your dashboard';
            echo '</div>';
        }
        ?>
    </div>
</body>
</html>
