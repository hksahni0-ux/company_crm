<?php
/**
 * Twilio Inbound Webhook
 * Receives incoming WhatsApp and SMS replies from Twilio and saves them
 * as direction='received' messages in crm_messages.
 *
 * Configure in Twilio console for each number/sandbox:
 *   "A message comes in" → POST
 *   https://yourdomain.com/company_crm/twilio-webhook.php?token=<TWILIO_WEBHOOK_TOKEN>
 *
 * For local testing with ngrok:
 *   ngrok http 80
 *   → use the ngrok URL above
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/messaging.php';

// Token-based security — reject requests without the correct token
$incomingToken = isset($_GET['token']) ? $_GET['token'] : '';
if (TWILIO_WEBHOOK_TOKEN === '' || $incomingToken !== TWILIO_WEBHOOK_TOKEN) {
    http_response_code(403);
    exit('Forbidden');
}

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

$from    = isset($_POST['From']) ? trim($_POST['From']) : '';
$body    = isset($_POST['Body']) ? trim($_POST['Body']) : '';
$numMedia = (int)($_POST['NumMedia'] ?? 0);

// Allow media-only messages (body may be empty when only an image/video is sent)
if (empty($from)) {
    twiml_respond();
    exit;
}

// Detect channel: Twilio prefixes WhatsApp numbers with "whatsapp:"
$channel = (strpos($from, 'whatsapp:') === 0) ? 'whatsapp' : 'sms';
$phone   = preg_replace('/^whatsapp:/', '', $from);  // strip prefix

// Normalise to digits only for matching
$digits = preg_replace('/[^\d]/', '', $phone);
if (empty($digits)) {
    twiml_respond();
    exit;
}

// Match lead by last 9 digits of mobile (handles +44 vs 07 variants)
$last9 = substr($digits, -9);

$lead = $db->fetchOne(
    "SELECT email, first_name, last_name FROM crm_leads
     WHERE REGEXP_REPLACE(COALESCE(mobile,''), '[^0-9]', '') LIKE ?
     ORDER BY created_at DESC LIMIT 1",
    ['%' . $last9]
);

// Unknown number: use E.164 phone as the contact identifier so the
// conversation still appears in the Messenger sidebar.
if (!$lead) {
    $e164 = messenger_normalise_e164($phone);
    $leadEmail = $e164; // stored in lead_email column as the contact key
    if (function_exists('writeLog')) {
        writeLog("Inbound {$channel} from unknown number {$phone} — stored as {$e164}", 'INFO');
    }
} else {
    $leadEmail = $lead['email'];
}

// Collect Twilio media attachments (images, videos, documents)
$attachments = [];
for ($i = 0; $i < $numMedia; $i++) {
    $mediaUrl      = $_POST["MediaUrl{$i}"]         ?? '';
    $mediaType     = $_POST["MediaContentType{$i}"] ?? '';
    if (!$mediaUrl) continue;
    $filename      = basename(parse_url($mediaUrl, PHP_URL_PATH)) ?: 'attachment';
    $attachments[] = ['url' => $mediaUrl, 'name' => $filename, 'mime' => $mediaType];
}

$attJson = $attachments ? json_encode($attachments) : null;

// Skip insert if there's nothing to store (no body and no media)
if (empty($body) && empty($attachments)) {
    twiml_respond();
    exit;
}

$db->execute(
    "INSERT INTO crm_messages
        (lead_email, direction, channel, body, sent_by, delivery_status, for_user_email, attachments)
     VALUES (?, 'received', ?, ?, ?, 'log_only', ?, ?)",
    [
        $leadEmail,
        $channel,
        $body ?: '',
        $lead ? trim(($lead['first_name'] ?? '') . ' ' . ($lead['last_name'] ?? '')) : $phone,
        defined('STAFF_NOTIFICATION_EMAIL') ? STAFF_NOTIFICATION_EMAIL : '',
        $attJson,
    ]
);

if (function_exists('writeLog')) {
    $name = $lead
        ? trim(($lead['first_name'] ?? '') . ' ' . ($lead['last_name'] ?? ''))
        : $phone;
    writeLog("Inbound {$channel} from {$phone} ({$name}) → {$leadEmail}" . ($attachments ? ' [' . count($attachments) . ' media]' : ''), 'INFO');
}

twiml_respond();
exit;

/** Send the required empty TwiML response — Twilio retries if we don't respond with XML */
function twiml_respond(): void {
    http_response_code(200);
    header('Content-Type: text/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?><Response></Response>';
}
