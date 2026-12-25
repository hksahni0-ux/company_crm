<?php
/**
 * CRM Webhook Processor Engine Core
 * Execution pipeline linking db, sanitizer, and mail modules together.
 * For: B2B Growth Expo CRM
 */

require_once 'db.php';

header('Content-Type: application/json');

// Security Key Verification Check
$webhook_secret = 'your_webhook_secret_key_change_me';
$incoming_secret = $_GET['secret'] ?? $_POST['secret'] ?? '';

if ($incoming_secret !== $webhook_secret) {
    http_response_code(401);
    exit(json_encode(['status' => 'error', 'message' => 'Unauthorized']));
}

try {
    // Capture raw multi-role Contact Form 7 payload string
    $json_data = file_get_contents('php://input');
    $payload = json_decode($json_data, true);

    // Identify standard email variable or Contact Form 7 'your-email' key natively
    $target_email = $payload['email'] ?? $payload['your-email'] ?? '';
    $target_email = filter_var(trim($target_email), FILTER_VALIDATE_EMAIL);

    if (!$payload || !$target_email) {
        throw new Exception('Invalid payload identity structural mapping.');
    }

    // STEP 1: ROUTE ROLE & SANITIZE DATA
    $lead_data = sanitizeLeadData($payload, $target_email);

    // STEP 2: DUPLICATE REJECTION ROUTINE
    if ($db->emailExists($lead_data['email'])) {
        $db->appendComment($lead_data['email'], '[SYSTEM: Duplicate entry caught]');
        exit(json_encode(['status' => 'duplicate', 'message' => 'Duplicate email catch state.']));
    }

    // STEP 3: CALCULATE NEXT FOLLOWUP DATE (Sunday Bypass)
    $next_followup = calculateNextFollowupDate();
    if (array_key_exists('next_followup', $lead_data)) {
        $lead_data['next_followup'] = $next_followup;
    }

    // STEP 4: WRITE INTO SQL DATABASE VIA DB LAYER ROUTING
    $lead_id = $db->insertLead($lead_data);
    if (!$lead_id) {
        throw new Exception('Insertion routine break.');
    }

    // STEP 5: EVALUATE CRM PIPELINE STATUS & TRIGGER EMAILS
    $status_info = determineStatusAndTriggerEmails($lead_data, $lead_id);

    // Operational logging check
    error_log("Webhook processed successfully for role [" . $lead_data['lead_source'] . "]: " . $lead_data['email']);

    http_response_code(200);
    echo json_encode([
        'status' => 'success',
        'role_processed' => $lead_data['lead_source'],
        'lead_database_id' => $lead_id,
        'next_followup' => $next_followup,
        'status_color' => $status_info['color'] ?? 'default'
    ]);

} catch (Exception $e) {
    error_log("Webhook execution error: " . $e->getMessage());
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}

// ==================== HELPER FUNCTIONS & ROUTING MATRIX ====================

/**
 * Calculate Next Followup Date
 * If tomorrow is Sunday, shift to Monday
 */
function calculateNextFollowupDate() {
    $tomorrow = new DateTime('tomorrow');
    if ($tomorrow->format('w') == 0) { 
        $tomorrow->modify('+1 day'); 
    }
    return $tomorrow->format('Y-m-d');
}

/**
 * Sanitize and validate lead data dynamically based on form layout role
 */
function sanitizeLeadData($payload, $validated_email) {
    // Detect Role identity matching text configurations
    $detected_role = $payload['lead_role'] ?? $payload['lead_source'] ?? '';
    
    // Auto-detect layout contextual clues if explicit hidden flags are absent
    if (empty($detected_role)) {
        if (isset($payload['Stand-Size']) || isset($payload['Exhibitor-MIS'])) {
            $detected_role = 'Exhibitor';
        } elseif (isset($payload['Time-Allocated']) || isset($payload['Pitch-Guideline'])) {
            $detected_role = 'Pitch Investor';
        } elseif (isset($payload['Interested-for'])) {
            $detected_role = 'Sponsors & Partners';
        } else {
            $detected_role = 'Speaker'; // Base Default
        }
    }

    // Normalize string variants
    if (stripos($detected_role, 'exhibitor') !== false) {
        $detected_role = 'Exhibitor';
    } elseif (stripos($detected_role, 'investor') !== false || stripos($detected_role, 'pitch') !== false) {
        $detected_role = 'Pitch Investor';
    } elseif (stripos($detected_role, 'sponsor') !== false || stripos($detected_role, 'partner') !== false) {
        $detected_role = 'Sponsors & Partners';
    } else {
        $detected_role = 'Speaker';
    }

    // Common Base Extractors
    $firstName = htmlspecialchars(trim($payload['first-name'] ?? $payload['first_name'] ?? ''));
    $lastName  = htmlspecialchars(trim($payload['last-name'] ?? $payload['last_name'] ?? ''));
    $mobile    = preg_replace('/[^0-9+\-\s()]/', '', $payload['phone-number'] ?? $payload['mobile'] ?? '');
    $showName  = htmlspecialchars(trim($payload['Mention-Title-of-Your-Talk'] ?? $payload['show_name'] ?? $payload['show'] ?? ''));
    $locationChoice = htmlspecialchars(trim($payload['Select-Location-of-Interest'] ?? $payload['show_name'] ?? $payload['show'] ?? ''));
    $interestedInValue = htmlspecialchars(trim($payload['interested_in'] ?? $payload['Interested-in'] ?? $payload['Interested In'] ?? $payload['Interested-for'] ?? ''));
    $companyWebsite = htmlspecialchars(trim($payload['company_website'] ?? $payload['Company Website'] ?? $payload['website'] ?? $payload['website_update'] ?? ''));
    $paymentMethod = htmlspecialchars(trim($payload['payment_method'] ?? $payload['Payment Method'] ?? ''));

    // Structural Multi-Branch Matrix Engine
    switch ($detected_role) {
        
        case 'Exhibitor':
            return [
                'assigned_to'            => htmlspecialchars($payload['assigned_to'] ?? 'Unassigned'),
                'lead_date'              => date('Y-m-d H:i:s'),
                'lead_source'            => 'Exhibitor Form',
                'first_name'             => $firstName,
                'last_name'              => $lastName,
                'company_name'           => htmlspecialchars(trim($payload['Business-Name'] ?? '')),
                'mobile'                 => $mobile,
                'email'                  => $validated_email,
                'show_name'              => $locationChoice ?: $showName,
                'next_followup'          => '', 
                'email_count'            => intval($payload['email_count'] ?? 0),
                'call_attempt'           => intval($payload['call_attempt'] ?? 0),
                'linkedin_msg'           => intval($payload['linkedin_msg'] ?? $payload['Linkedin-Msg'] ?? 0),
                'whatsapp_msg_count'     => intval($payload['whatsapp_msg_count'] ?? 0),
                'comments'               => htmlspecialchars(trim($payload['Describe-your-talk-session'] ?? '')),
                'pitch_deck_url'         => filter_var($payload['pitch_deck_url'] ?? '', FILTER_VALIDATE_URL) ?: '',
                'interested_in'          => $interestedInValue,
                'follow_up_count'        => intval($payload['follow_up_count'] ?? 0),
                'last_follow_up_date'    => null,
                'reply_status'           => htmlspecialchars($payload['reply_status'] ?? 'fresh'),
                'linkedin_headline'      => htmlspecialchars($payload['LINKEDIN-HEADLINE'] ?? ''),
                'linkedin_reply'         => htmlspecialchars($payload['LINKEDIN-REPLY'] ?? ''),
                'linkedin_url'           => filter_var($payload['LinkedIn-ProfileLink'] ?? '', FILTER_VALIDATE_URL) ?: '',
                'stand_size'             => htmlspecialchars($payload['Stand-Size'] ?? ''),
                'amount'                 => floatval($payload['Amount'] ?? 0.00),
                'crm_update'             => date('Y-m-d H:i:s'),
                'crm_lead_id'            => htmlspecialchars($payload['crm_lead_id'] ?? ''),
                'eventbrite_update'      => null,
                'exhibitor_mis'          => htmlspecialchars($payload['Exhibitor-MIS'] ?? ''),
                'welcome_email'          => null,
                'welcome_msg'            => null,
                'canva_update'           => null,
                'company_website'        => $companyWebsite,
                'website_update'         => $companyWebsite ?: null,
                'social_media_post'      => null,
                'payment_method'         => $paymentMethod,
                'payment_status'         => htmlspecialchars($payload['Payment-Status'] ?? 'Pending'),
                'whatsapp_permission'    => htmlspecialchars($payload['Whatsapp_Permission'] ?? 'No'),
                'sms_status'             => htmlspecialchars($payload['SMS_STATUS'] ?? 'Pending'),
                'workflow_identifier'    => htmlspecialchars($payload['Workflow-Identifier'] ?? 'Exhibitor_Flow'),
                'every_catch_crm'        => htmlspecialchars($payload['EVERY-CATCH-CRM'] ?? '')
            ];

        case 'Pitch Investor':
            return [
                'lead_date'              => date('Y-m-d H:i:s'),
                'lead_source'            => 'Pitch Investor Form',
                'first_name'             => $firstName,
                'last_name'              => $lastName,
                'company_name'           => htmlspecialchars(trim($payload['Business-Name'] ?? '')),
                'mobile'                 => $mobile,
                'email'                  => $validated_email,
                'show_name'              => $locationChoice ?: $showName,
                'interested_in'          => $interestedInValue,
                'next_followup'          => '',
                'call_attempt'           => intval($payload['call_attempt'] ?? 0),
                'linkedin_count'         => intval($payload['linkedin_msg'] ?? 0),
                'whatsapp_count'         => intval($payload['whatsapp'] ?? 0),
                'sms_status'             => htmlspecialchars($payload['sms'] ?? ''),
                'comments'               => htmlspecialchars(trim($payload['Describe-your-talk-session'] ?? '')),
                'time_allocated'         => htmlspecialchars($payload['Time-Allocated'] ?? ''),
                'welcome_email'          => null,
                'pitch_guideline'        => htmlspecialchars($payload['Pitch-Guideline'] ?? ''),
                'last_follow_up_date'    => null,
                'reply_status'           => htmlspecialchars($payload['reply_status'] ?? 'fresh'),
                'wa_sms_status'          => htmlspecialchars($payload['WA/SMS'] ?? ''),
                'linkedin_headline'      => htmlspecialchars($payload['LINKEDIN-HEADLINE'] ?? ''),
                'linkedin_reply'         => htmlspecialchars($payload['LINKEDIN-REPLY'] ?? ''),
                'linkedin_url'           => filter_var($payload['LinkedIn-ProfileLink'] ?? '', FILTER_VALIDATE_URL) ?: '',
                'stand_size'             => htmlspecialchars($payload['Stand-Size'] ?? ''),
                'amount'                 => floatval($payload['Amount'] ?? 0.00),
                'crm_update'             => date('Y-m-d H:i:s'),
                'eventbrite_update'      => null,
                'exhibitor_mis'          => htmlspecialchars($payload['Exhibitor-MIS'] ?? ''),
                'welcome_msg'            => null,
                'canva_update'           => null,
                'website_update'         => null,
                'social_media_post'      => null,
                'payment_status'         => htmlspecialchars($payload['Payment-Status'] ?? 'Pending'),
                'crm_lead_id'            => htmlspecialchars($payload['crm_lead_id'] ?? '')
            ];

        case 'Sponsor & Partner':
            return [
                'lead_date'              => date('Y-m-d H:i:s'),
                'lead_source'            => 'Sponsors & Partners Form',
                'first_name'             => $firstName,
                'last_name'              => $lastName,
                'designation'            => htmlspecialchars(trim($payload['Yourcorporatetitle'] ?? '')),
                'company_name'           => htmlspecialchars(trim($payload['Business-Name'] ?? '')),
                'interested_in'          => $interestedInValue,
                'comments'               => htmlspecialchars(trim($payload['Describe-your-talk-session'] ?? '')),
                'mobile'                 => $mobile,
                'email'                  => $validated_email,
                'show_name'              => $locationChoice ?: $showName,
                'company_website'        => $companyWebsite,
                'payment_method'         => $paymentMethod
            ];

        case 'Speaker':
        default:
            return [
                'assigned_to'            => htmlspecialchars($payload['assigned_to'] ?? 'Unassigned'),
                'lead_date'              => date('Y-m-d H:i:s'),
                'lead_source'            => 'Speaker Form',
                'first_name'             => $firstName,
                'last_name'              => $lastName,
                'company_name'           => htmlspecialchars(trim($payload['Business-Name'] ?? '')),
                'mobile'                 => $mobile,
                'email'                  => $validated_email,
                'show_name'              => $locationChoice ?: $showName,
                'interested_in'          => $interestedInValue,
                'company_website'        => $companyWebsite,
                'payment_method'         => $paymentMethod,
                'next_followup'          => '', 
                'call_attempt'           => intval($payload['call_attempt'] ?? 0),
                'email_count'            => intval($payload['email_count'] ?? 0),
                'whatsapp_count'         => intval($payload['whatsapp_msg_count'] ?? 0),
                'company_website'        => $companyWebsite,
                'payment_method'         => $paymentMethod,
                'linkedin_count'         => intval($payload['linkedin_msg'] ?? 0),
                'meeting_booked'         => intval($payload['meeting_booked'] ?? 0),
                'comments'               => htmlspecialchars(trim($payload['Describe-your-talk-session'] ?? '')),
                'pitch_deck_url'         => filter_var($payload['pitch_deck_url'] ?? '', FILTER_VALIDATE_URL) ?: '',
                'email_sent_date'        => null, 
                'reply_status'           => htmlspecialchars($payload['reply_status'] ?? 'fresh'),
                'designation'            => htmlspecialchars(trim($payload['Yourcorporatetitle'] ?? '')),
                'company_website'        => $companyWebsite,
                'payment_method'         => $paymentMethod,
                'company_linkedin'       => filter_var($payload['Business-linkedln-page-or-Website'] ?? '', FILTER_VALIDATE_URL) ?: '',
                'personal_linkedin'      => filter_var($payload['LinkedIn-ProfileLink'] ?? '', FILTER_VALIDATE_URL) ?: '',
                'crm_lead_id'            => htmlspecialchars($payload['crm_lead_id'] ?? ''),
                'crm_update'             => date('Y-m-d H:i:s')
            ];
    }
}
/**
 * Determine Status Color, Update Database, and Trigger Emails
 */
function determineStatusAndTriggerEmails($lead_data, $lead_id) {
    global $db;
    $email_sent = [];

    $lead = $db->getLeadByEmail($lead_data['email']);
    if (!$lead) return ['color' => 'default'];

    $status_info = $db->evaluateStatusAndColors($lead);
    $db->updateStatusColor($lead_data['email'], $status_info['color']);

    if ($status_info['color'] === 'red') {
        $db->disableEmailAutomation($lead_data['email']);
        return ['color' => 'red'];
    }
    if ($status_info['color'] === 'dark_green') return ['color' => 'dark_green', 'email_sent' => sendConfirmedEmail($lead_data, $lead_id)];
    if ($status_info['color'] === 'light_green') return ['color' => 'light_green', 'email_sent' => sendHappyToProceedEmail($lead_data, $lead_id)];
    if ($status_info['color'] === 'yellow') return ['color' => 'yellow', 'email_sent' => sendMeetingBookedNotification($lead_data, $lead_id)];

    return ['color' => 'default', 'email_sent' => sendDefaultAutomatedEmail($lead_data, $lead_id)];
}

// ==================== EMAIL AUTOMATION FUNCTIONS ====================

/**
 * Send Meeting Booked Notification (To Staff)
 */
function sendMeetingBookedNotification($lead_data, $lead_id) {
    $staff_email = 'team@b2bgrowthexpo.com'; 
    $firstName = $lead_data['first_name'] ?? 'New';
    $lastName = $lead_data['last_name'] ?? 'Lead';
    $subject = '🔔 [ACTION] Discussion in Progress - ' . htmlspecialchars($firstName . ' ' . $lastName);
    
    $company = $lead_data['company_name'] ?? 'N/A';
    $mobile = $lead_data['mobile'] ?? 'N/A';
    $designation = $lead_data['designation'] ?? 'N/A';
    $comments = $lead_data['comments'] ?? 'No comments provided.';
    $source = $lead_data['lead_source'] ?? 'Web Form';
    
    $body = "
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset='UTF-8'>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .alert { background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; border-radius: 5px; }
            table { width: 100%; border-collapse: collapse; margin: 20px 0; }
            th, td { text-align: left; padding: 10px; border-bottom: 1px solid #ddd; }
            th { background: #f8f9fa; font-weight: bold; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='alert'>
                <h2>⚠️ Human Intervention Required</h2>
                <p>This lead has activity indicating a discussion in progress. Please review and follow up accordingly.</p>
            </div>
            <table>
                <tr><th>Field</th><th>Value</th></tr>
                <tr><td>Role Type</td><td>" . htmlspecialchars($source) . "</td></tr>
                <tr><td>Name</td><td>" . htmlspecialchars($firstName . ' ' . $lastName) . "</td></tr>
                <tr><td>Email</td><td>" . htmlspecialchars($lead_data['email']) . "</td></tr>
                <tr><td>Company</td><td>" . htmlspecialchars($company) . "</td></tr>
                <tr><td>Mobile</td><td>" . htmlspecialchars($mobile) . "</td></tr>
                <tr><td>Designation</td><td>" . htmlspecialchars($designation) . "</td></tr>
                <tr><td>Comments</td><td>" . htmlspecialchars($comments) . "</td></tr>
            </table>
            <p><strong>CRM Lead ID:</strong> " . htmlspecialchars($lead_id) . "</p>
            <p>Please log in to the CRM dashboard to manage this lead.</p>
        </div>
    </body>
    </html>";
    return sendEmail($staff_email, $subject, $body);
}

/**
 * Send Default Welcome Email (Automated Sequence)
 */
function sendDefaultAutomatedEmail($lead_data, $lead_id) {
    $to = $lead_data['email'];
    $subject = "🎯 Welcome to B2B Growth Expo - Let's Connect!";
    $firstName = $lead_data['first_name'] ?? 'there';
    $source = $lead_data['lead_source'] ?? 'B2B Growth Expo';
    
    $body = "
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset='UTF-8'>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px; border-radius: 5px; text-align: center; }
            .content { padding: 20px 0; }
            .footer { font-size: 12px; color: #999; text-align: center; padding-top: 20px; }
            .btn { background: #667eea; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1>Welcome to B2B Growth Expo!</h1>
            </div>
            <div class='content'>
                <p>Hi " . htmlspecialchars($firstName) . ",</p>
                <p>Thank you for your interest in B2B Growth Expo as a " . htmlspecialchars($source) . ". We're excited to connect with you and explore how we can help your business grow.</p>
                <p>Over the next few days, our team will be reaching out to discuss your goals and how our expo can benefit your organization.</p>
                <p style='margin: 20px 0;'><a href='https://b2bgrowthexpo.com' class='btn'>Learn More About Our Expo</a></p>
                <p>If you have any questions in the meantime, feel free to reply to this email.</p>
                <p>Best regards,<br>B2B Growth Expo Team</p>
            </div>
            <div class='footer'><p>You received this email because you registered at B2B Growth Expo.</p></div>
        </div>
    </body>
    </html>";
    return sendEmail($to, $subject, $body);
}
/**
 * Send "Happy to Proceed" Automated Email
 */
function sendHappyToProceedEmail($lead_data, $lead_id) {
    $to = $lead_data['email'];
    $subject = '✅ Quotation Sent - Next Steps';
    $firstName = $lead_data['first_name'] ?? 'there';
    
    $body = "
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset='UTF-8'>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background: #90EE90; color: #228B22; padding: 20px; border-radius: 5px; text-align: center; }
            .content { padding: 20px 0; }
            .btn { background: #228B22; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'><h1>✅ Quotation Sent</h1></div>
            <div class='content'>
                <p>Hi " . htmlspecialchars($firstName) . ",</p>
                <p>We have sent a quotation to you. Please review the quotation and reply to continue the discussion.</p>
                <p>Our team will follow up shortly to address any questions and move the process forward.</p>
                <p style='margin: 20px 0;'><a href='https://b2bgrowthexpo.com' class='btn'>View Quotation</a></p>
                <p>In the meantime, if you have any questions, don't hesitate to reach out.</p>
                <p>Best regards,<br>B2B Growth Expo Team</p>
            </div>
        </div>
    </body>
    </html>";
    return sendEmail($to, $subject, $body);
}
/**
 * Send "Confirmed" Email & Shut Off Future Automation
 */
function sendConfirmedEmail($lead_data, $lead_id) {
    global $db;
    $to = $lead_data['email'];
    $subject = '🎉 Deal Confirmed! Welcome to B2B Growth Expo';
    $firstName = $lead_data['first_name'] ?? 'there';
    
    $body = "
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset='UTF-8'>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background: #228B22; color: white; padding: 20px; border-radius: 5px; text-align: center; }
            .content { padding: 20px 0; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'><h1>🎉 Deal Confirmed</h1></div>
            <div class='content'>
                <p>Hi " . htmlspecialchars($firstName) . ",</p>
                <p>Congratulations! This lead has been marked as a deal confirmed. Future automated outreach has been disabled for this lead.</p>
                <p>Our team will follow any post-sale processes as required and reach out with onboarding details if applicable.</p>
                <p>Best regards,<br>B2B Growth Expo Team</p>
            </div>
        </div>
    </body>
    </html>";
    
    $result = sendEmail($to, $subject, $body);
    $db->disableEmailAutomation($lead_data['email']);
    return $result;
}
/**
 * Generic Email Sender Function
 */
function sendEmail($to, $subject, $body) {
    $headers = "MIME-Version: 1.0\r\n";
    $headers .= "Content-type: text/html; charset=UTF-8\r\n";
    $headers .= "From: noreply@b2bgrowthexpo.com\r\n";
    $headers .= "Reply-To: support@b2bgrowthhub.com\r\n";
    $headers .= "X-Mailer: B2B Growth Expo CRM\r\n";
    
    try {
        // Native server mail delivery engine execution
        $mail_sent = @mail($to, $subject, $body, $headers);
        
        if ($mail_sent) {
            error_log("Email sent to: " . $to);
            return [
                'success' => true,
                'to' => $to,
                'subject' => $subject,
                'timestamp' => date('Y-m-d H:i:s')
            ];
        } else {
            error_log("Failed to send email to: " . $to);
            return [
                'success' => false,
                'to' => $to,
                'error' => 'Mail send failed'
            ];
        }
    } catch (Exception $e) {
        error_log("Email exception: " . $e->getMessage());
        return [
            'success' => false,
            'to' => $to,
            'error' => $e->getMessage()
        ];
    }
}
?>

