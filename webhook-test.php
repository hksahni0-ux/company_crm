<?php
/**
 * Webhook Test Script
 * Use this to test webhook functionality locally and in production
 * Access: https://b2bgrowthexpo.com/crm/webhook-test.php
 * 
 * SECURITY WARNING: Only enable during development
 */

// SECURITY: Restrict access by IP or disable in production
$allowed_ips = ['127.0.0.1', '::1']; // localhost only
$current_ip = $_SERVER['REMOTE_ADDR'] ?? '';

// Comment out the check below to allow testing from any IP (NOT RECOMMENDED FOR PRODUCTION)
// if (!in_array($current_ip, $allowed_ips)) {
//     http_response_code(403);
//     die('Access denied. Your IP: ' . $current_ip);
// }

require_once 'config.php';

$test_results = [];
$test_status = 'pending';

// Check if form was submitted
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_test'])) {
    $test_type = $_POST['test_type'] ?? 'basic';
    
    // Prepare test data
    $test_data = [
        'secret' => WEBHOOK_SECRET,
        'first_name' => 'Test',
        'last_name' => 'Lead_' . time(),
        'email' => 'test_' . time() . '@example.com',
        'mobile' => '+1-555-0123',
        'company_name' => 'Test Company',
        'designation' => 'Manager',
        'lead_source' => 'Test',
        'interested_in' => 'Exhibitor',
        'show_name' => 'Bournemouth',
        'company_linkedin' => 'https://www.linkedin.com/company/test-company',
        'personal_linkedin' => 'https://www.linkedin.com/in/test-lead',
        'whatsapp_count' => 0,
        'linkedin_count' => 0,
        'call_attempt' => 0,
        'email_count' => 0,
        'meeting_booked' => 0,
        'reply_status' => 'fresh',
        'comments' => 'Test lead creation',
        'pitch_deck_url' => 'https://example.com/pitch-deck.pdf'
    ];

    // Add test-specific data (using canonical statuses)
    if ($test_type === 'followup_initiated') {
        $test_data['reply_status'] = 'followup initiated';
        $test_data['comments'] = 'Test: Followup Initiated';
    } elseif ($test_type === 'discussion_in_progress') {
        $test_data['meeting_booked'] = 1;
        $test_data['reply_status'] = 'discussion in progress';
        $test_data['comments'] = 'Test: Discussion in Progress';
    } elseif ($test_type === 'quotation_sent') {
        $test_data['interested_in'] = 'Sponsor & Partner';
        $test_data['reply_status'] = 'quotation sent';
        $test_data['comments'] = 'Quotation Sent - Test lead';
    } elseif ($test_type === 'deal_confirmed') {
        $test_data['interested_in'] = 'Pitch Investor';
        $test_data['reply_status'] = 'deal confirmed';
        $test_data['comments'] = 'Deal Confirmed - Test lead';
    } elseif ($test_type === 'not_interested') {
        $test_data['reply_status'] = 'not interested';
        $test_data['comments'] = 'Not Interested - Test lead';
    } elseif ($test_type === 'duplicate_entry') {
        $test_data['reply_status'] = 'duplicate entry';
        $test_data['comments'] = 'Duplicate Entry test lead';
    } elseif ($test_type === 'sunday_bypass') {
        $test_data['interested_in'] = 'Speaker';
        $test_data['comments'] = 'Test Sunday bypass';
    }

    // Send webhook request
    $webhook_url = SITE_URL . '/crm/webhook-processor.php?secret=' . urlencode(WEBHOOK_SECRET);
    $json_data = json_encode($test_data);

    $ch = curl_init($webhook_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $json_data);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // For testing only
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $response_data = json_decode($response, true);

    $test_results = [
        'type' => $test_type,
        'timestamp' => date('Y-m-d H:i:s'),
        'webhook_url' => $webhook_url,
        'test_email' => $test_data['email'],
        'request_payload' => $test_data,
        'http_code' => $http_code,
        'response' => $response_data,
        'raw_response' => $response
    ];

    $test_status = ($http_code === 200) ? 'success' : 'failed';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CRM Webhook Tester</title>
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
            padding: 40px 20px;
        }

        .container {
            max-width: 1000px;
            margin: 0 auto;
        }

        .header {
            text-align: center;
            color: white;
            margin-bottom: 40px;
        }

        .header h1 {
            font-size: 32px;
            margin-bottom: 10px;
        }

        .content {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }

        .card {
            background: white;
            border-radius: 8px;
            padding: 30px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2);
        }

        .card h2 {
            margin-bottom: 20px;
            color: #333;
            font-size: 20px;
        }

        .form-group {
            margin-bottom: 15px;
        }

        label {
            display: block;
            margin-bottom: 5px;
            font-weight: 600;
            color: #333;
            font-size: 13px;
        }

        select, input, textarea {
            width: 100%;
            padding: 10px;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }

        select:focus, input:focus, textarea:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }

        .btn {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 12px 24px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-weight: 600;
            transition: transform 0.2s ease;
            width: 100%;
        }

        .btn:hover {
            transform: translateY(-2px);
        }

        .test-options {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .test-option {
            display: flex;
            align-items: center;
        }

        .test-option input[type="radio"] {
            width: auto;
            margin-right: 10px;
        }

        .test-option label {
            margin-bottom: 0;
            flex: 1;
        }

        .results {
            grid-column: 1 / -1;
        }

        .result-status {
            padding: 20px;
            border-radius: 4px;
            margin-bottom: 20px;
            font-weight: 600;
        }

        .result-status.success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        .result-status.failed {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        .result-details {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 4px;
            font-family: 'Courier New', monospace;
            font-size: 12px;
            overflow-x: auto;
            border: 1px solid #dee2e6;
        }

        .result-row {
            display: grid;
            grid-template-columns: 150px 1fr;
            gap: 10px;
            padding: 10px 0;
            border-bottom: 1px solid #dee2e6;
        }

        .result-row:last-child {
            border-bottom: none;
        }

        .result-label {
            font-weight: 600;
            color: #667eea;
        }

        .result-value {
            color: #333;
            word-break: break-all;
        }

        .status-badge {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 3px;
            font-size: 12px;
            font-weight: 600;
        }

        .status-badge.http-200 {
            background: #d4edda;
            color: #155724;
        }

        .status-badge.http-error {
            background: #f8d7da;
            color: #721c24;
        }

        .json-block {
            background: #1e1e1e;
            color: #d4d4d4;
            padding: 15px;
            border-radius: 4px;
            overflow-x: auto;
            margin: 10px 0;
        }

        @media (max-width: 768px) {
            .content {
                grid-template-columns: 1fr;
            }

            .card {
                padding: 20px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🧪 CRM Webhook Tester</h1>
            <p>Test webhook functionality and data automation</p>
        </div>

        <div class="content">
            <!-- Test Form -->
            <div class="card">
                <h2>Test Configuration</h2>

                <form method="POST" action="">
                    <div class="form-group">
                        <label>Select Test Type</label>
                        <div class="test-options">
                            <div class="test-option">
                                <input type="radio" id="test_basic" name="test_type" value="basic" checked>
                                <label for="test_basic">Fresh Lead (White Status)</label>
                            </div>

                            <div class="test-option">
                                <input type="radio" id="test_followup" name="test_type" value="followup_initiated">
                                <label for="test_followup">Followup Initiated (White Status)</label>
                            </div>

                            <div class="test-option">
                                <input type="radio" id="test_discussion" name="test_type" value="discussion_in_progress">
                                <label for="test_discussion">Discussion in Progress (Yellow Status)</label>
                            </div>

                            <div class="test-option">
                                <input type="radio" id="test_quotation" name="test_type" value="quotation_sent">
                                <label for="test_quotation">Quotation Sent (Light Green)</label>
                            </div>

                            <div class="test-option">
                                <input type="radio" id="test_deal" name="test_type" value="deal_confirmed">
                                <label for="test_deal">Deal Confirmed (Dark Green)</label>
                            </div>

                            <div class="test-option">
                                <input type="radio" id="test_not_interested" name="test_type" value="not_interested">
                                <label for="test_not_interested">Not Interested (Red)</label>
                            </div>

                            <div class="test-option">
                                <input type="radio" id="test_duplicate" name="test_type" value="duplicate_entry">
                                <label for="test_duplicate">Duplicate Entry (Grey)</label>
                            </div>

                            <div class="test-option">
                                <input type="radio" id="test_sunday" name="test_type" value="sunday_bypass">
                                <label for="test_sunday">Sunday Bypass Logic</label>
                            </div>
                        </div>
                    </div>

                    <button type="submit" name="run_test" value="1" class="btn">▶ Run Test</button>
                </form>

                <hr style="margin: 20px 0; border: none; border-top: 1px solid #ddd;">

                <div style="margin-top: 20px;">
                    <h3 style="margin-bottom: 10px; font-size: 14px; color: #333;">Configuration Status</h3>
                    <div style="background: #f8f9fa; padding: 10px; border-radius: 4px; font-size: 12px;">
                        <div><strong>Site URL:</strong> <?php echo SITE_URL; ?></div>
                        <div><strong>Webhook Secret:</strong> <?php echo substr(WEBHOOK_SECRET, 0, 8); ?>...***</div>
                        <div><strong>Environment:</strong> <?php echo APP_ENV; ?></div>
                        <div><strong>Your IP:</strong> <?php echo getClientIP(); ?></div>
                    </div>
                </div>
            </div>

            <!-- Results Panel -->
            <div class="card">
                <h2>Test Results</h2>

                <?php if ($test_status === 'pending'): ?>
                    <div style="text-align: center; padding: 40px 0; color: #999;">
                        <p>👈 Select a test type and click "Run Test" to begin</p>
                    </div>
                <?php else: ?>
                    <div class="result-status <?php echo $test_status; ?>">
                        <?php if ($test_status === 'success'): ?>
                            ✅ Test Passed (HTTP <?php echo $test_results['http_code']; ?>)
                        <?php else: ?>
                            ❌ Test Failed (HTTP <?php echo $test_results['http_code']; ?>)
                        <?php endif; ?>
                    </div>

                    <div class="result-details">
                        <div class="result-row">
                            <div class="result-label">Test Type:</div>
                            <div class="result-value"><?php echo ucfirst($test_results['type']); ?></div>
                        </div>

                        <div class="result-row">
                            <div class="result-label">Timestamp:</div>
                            <div class="result-value"><?php echo $test_results['timestamp']; ?></div>
                        </div>

                        <div class="result-row">
                            <div class="result-label">HTTP Code:</div>
                            <div class="result-value">
                                <span class="status-badge <?php echo ($test_results['http_code'] === 200) ? 'http-200' : 'http-error'; ?>">
                                    <?php echo $test_results['http_code']; ?>
                                </span>
                            </div>
                        </div>

                        <div class="result-row">
                            <div class="result-label">Test Email:</div>
                            <div class="result-value"><?php echo $test_results['test_email']; ?></div>
                        </div>

                        <div class="result-row">
                            <div class="result-label">Response:</div>
                            <div class="result-value">
                                <?php if (isset($test_results['response']['status'])): ?>
                                    <strong><?php echo $test_results['response']['status']; ?></strong>
                                    <?php if (isset($test_results['response']['message'])): ?>
                                        - <?php echo $test_results['response']['message']; ?>
                                    <?php endif; ?>
                                <?php else: ?>
                                    Unable to parse response
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div style="margin-top: 20px;">
                        <h3 style="font-size: 12px; margin-bottom: 10px; color: #333;">Raw Response</h3>
                        <div class="json-block">
                            <?php echo htmlspecialchars(json_encode($test_results['response'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
        // Helper function for client IP
        function getClientIP() {
            // This would be server-side in real implementation
            return 'See server logs';
        }
    </script>
</body>
</html>
