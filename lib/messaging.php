<?php
/**
 * Outbound Messaging Dispatcher
 * Handles WhatsApp (Twilio), SMS (Twilio), and Email (cPanel SMTP via PHPMailer)
 * Returns ['status' => 'sent'|'failed'|'log_only', 'error' => string|null]
 *
 * log_only: credentials not configured, or channel=note.
 * failed:   credentials configured but API/SMTP rejected the send.
 * sent:     API/SMTP accepted the message.
 */

/**
 * Master dispatcher — routes to the correct channel handler.
 * $smtpCreds: optional per-user SMTP credential array (overrides config.php constants for email channel).
 */
function messenger_send(string $channel, string $toEmail, string $toPhone, string $body, ?array $smtpCreds = null, array $opts = []): array {
    switch ($channel) {
        case 'whatsapp':
            if (!defined('TWILIO_ACCOUNT_SID') || TWILIO_ACCOUNT_SID === '' ||
                !defined('TWILIO_WHATSAPP_FROM') || TWILIO_WHATSAPP_FROM === '') {
                return ['status' => 'log_only', 'error' => null];
            }
            if (empty(trim($toPhone))) {
                return ['status' => 'failed', 'error' => 'No phone number on lead record.'];
            }
            return messenger_send_whatsapp($toPhone, $body, $opts['attachments'] ?? []);

        case 'sms':
            if (!defined('TWILIO_ACCOUNT_SID') || TWILIO_ACCOUNT_SID === '' ||
                !defined('TWILIO_SMS_FROM') || TWILIO_SMS_FROM === '') {
                return ['status' => 'log_only', 'error' => null];
            }
            if (empty(trim($toPhone))) {
                return ['status' => 'failed', 'error' => 'No phone number on lead record.'];
            }
            return messenger_send_sms($toPhone, $body, $opts['attachments'] ?? []);

        case 'email':
            if ($smtpCreds && !empty($smtpCreds['host']) && !empty($smtpCreds['username'])) {
                if (empty(trim($toEmail))) {
                    return ['status' => 'failed', 'error' => 'No email address on lead record.'];
                }
                return messenger_send_email($toEmail, $body, $smtpCreds, $opts);
            }
            if (!defined('SMTP_HOST') || SMTP_HOST === '' ||
                !defined('SMTP_USERNAME') || SMTP_USERNAME === '') {
                return ['status' => 'log_only', 'error' => null];
            }
            if (empty(trim($toEmail))) {
                return ['status' => 'failed', 'error' => 'No email address on lead record.'];
            }
            return messenger_send_email($toEmail, $body, null, $opts);

        case 'note':
        default:
            return ['status' => 'log_only', 'error' => null];
    }
}

/**
 * Send a WhatsApp message via Twilio.
 * Supports multiple attachments: first is sent with the body; each extra is a follow-up media-only message.
 */
function messenger_send_whatsapp(string $toPhone, string $body, array $attachments = []): array {
    $sid  = TWILIO_ACCOUNT_SID;
    $tok  = TWILIO_AUTH_TOKEN;
    $from = 'whatsapp:' . TWILIO_WHATSAPP_FROM;
    $to   = 'whatsapp:' . messenger_normalise_e164($toPhone);
    $url  = "https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json";

    // First message: body + optional first media
    $fields = ['From' => $from, 'To' => $to, 'Body' => $body];
    if (!empty($attachments[0]['url'])) {
        $mediaUrl = $attachments[0]['url'];
        // Ensure absolute URL
        if (!preg_match('#^https?://#', $mediaUrl)) {
            $mediaUrl = rtrim(defined('SITE_URL') ? SITE_URL : '', '/') . '/' . ltrim($mediaUrl, '/');
        }
        $fields['MediaUrl'] = $mediaUrl;
    }
    $result = _twilio_curl_post($url, $fields, $sid, $tok);
    if ($result['status'] === 'failed') return $result;

    // Subsequent attachments: one follow-up message per extra file
    foreach (array_slice($attachments, 1) as $att) {
        if (empty($att['url'])) continue;
        $mediaUrl = $att['url'];
        if (!preg_match('#^https?://#', $mediaUrl)) {
            $mediaUrl = rtrim(defined('SITE_URL') ? SITE_URL : '', '/') . '/' . ltrim($mediaUrl, '/');
        }
        _twilio_curl_post($url, [
            'From'     => $from,
            'To'       => $to,
            'Body'     => '',
            'MediaUrl' => $mediaUrl,
        ], $sid, $tok);
    }

    return $result;
}

/**
 * Send an SMS (or MMS if attachments present) via Twilio.
 */
function messenger_send_sms(string $toPhone, string $body, array $attachments = []): array {
    $sid    = TWILIO_ACCOUNT_SID;
    $tok    = TWILIO_AUTH_TOKEN;
    $url    = "https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json";
    $fields = [
        'From' => TWILIO_SMS_FROM,
        'To'   => messenger_normalise_e164($toPhone),
        'Body' => $body,
    ];
    // MMS: attach first media file (US/CA numbers only; international numbers ignore MediaUrl)
    if (!empty($attachments[0]['url'])) {
        $mediaUrl = $attachments[0]['url'];
        if (!preg_match('#^https?://#', $mediaUrl)) {
            $mediaUrl = rtrim(defined('SITE_URL') ? SITE_URL : '', '/') . '/' . ltrim($mediaUrl, '/');
        }
        $fields['MediaUrl'] = $mediaUrl;
    }
    $result = _twilio_curl_post($url, $fields, $sid, $tok);
    if ($result['status'] === 'failed') return $result;

    // Send extra attachments as separate SMS/MMS messages
    foreach (array_slice($attachments, 1) as $att) {
        if (empty($att['url'])) continue;
        $mediaUrl = $att['url'];
        if (!preg_match('#^https?://#', $mediaUrl)) {
            $mediaUrl = rtrim(defined('SITE_URL') ? SITE_URL : '', '/') . '/' . ltrim($mediaUrl, '/');
        }
        _twilio_curl_post($url, [
            'From'     => TWILIO_SMS_FROM,
            'To'       => messenger_normalise_e164($toPhone),
            'Body'     => '',
            'MediaUrl' => $mediaUrl,
        ], $sid, $tok);
    }

    return $result;
}

/**
 * Send an email via PHPMailer.
 * $creds: optional ['host','port','username','password','encryption','from_email','from_name']
 *         If null, falls back to config.php SMTP_* constants.
 */
function messenger_send_email(string $toEmail, string $body, ?array $creds = null, array $opts = []): array {
    $base = __DIR__ . '/PHPMailer/';
    require_once $base . 'Exception.php';
    require_once $base . 'PHPMailer.php';
    require_once $base . 'SMTP.php';

    $host       = $creds['host']       ?? (defined('SMTP_HOST')     ? SMTP_HOST     : '');
    $port       = (int)($creds['port'] ?? (defined('SMTP_PORT')     ? SMTP_PORT     : 465));
    $username   = $creds['username']   ?? (defined('SMTP_USERNAME') ? SMTP_USERNAME : '');
    $password   = $creds['password']   ?? (defined('SMTP_PASSWORD') ? SMTP_PASSWORD : '');
    $encryption = $creds['encryption'] ?? 'ssl';
    $fromEmail  = $creds['from_email'] ?? (defined('MAIL_FROM_EMAIL') ? MAIL_FROM_EMAIL : $username);
    $fromName   = $creds['from_name']  ?? (defined('MAIL_FROM_NAME')  ? MAIL_FROM_NAME  : 'B2B Growth Expo');

    $subject     = !empty($opts['subject'])     ? $opts['subject']     : 'Message from B2B Growth Expo';
    $ccList      = !empty($opts['cc'])          ? (array)$opts['cc']   : [];
    $bccList     = !empty($opts['bcc'])         ? (array)$opts['bcc']  : [];
    $toExtra     = !empty($opts['to_extra'])    ? (array)$opts['to_extra'] : [];
    $isHtml      = !empty($opts['is_html']);
    $attachments = !empty($opts['attachments']) ? (array)$opts['attachments'] : [];

    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host     = $host;
        $mail->SMTPAuth = true;
        $mail->Username = $username;
        $mail->Password = $password;
        $mail->Port     = $port;

        if ($port === 587 || $encryption === 'tls') {
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        }

        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($toEmail);
        foreach ($toExtra  as $a) { if ($a) $mail->addAddress($a); }
        foreach ($ccList   as $a) { if ($a) $mail->addCC($a); }
        foreach ($bccList  as $a) { if ($a) $mail->addBCC($a); }

        $mail->Subject = $subject;

        // Assign a deterministic Message-ID so we can store and reference it later
        $idDomain = $fromEmail ? substr($fromEmail, strpos($fromEmail, '@') + 1) : 'mail.local';
        $generatedMsgId = '<crm.' . uniqid('', true) . '@' . $idDomain . '>';
        $mail->MessageID = $generatedMsgId;

        // Threading headers — wire this email into an existing thread when provided
        if (!empty($opts['in_reply_to'])) {
            $mail->addCustomHeader('In-Reply-To', $opts['in_reply_to']);
            $refs = !empty($opts['references']) ? $opts['references'] : $opts['in_reply_to'];
            $mail->addCustomHeader('References', $refs);
        }

        if ($isHtml) {
            $mail->isHTML(true);
            $mail->Body    = $body;
            $mail->AltBody = strip_tags($body);
        } else {
            $mail->isHTML(false);
            $mail->Body = $body;
        }

        foreach ($attachments as $att) {
            $absPath = defined('__DIR__') ? (rtrim(dirname(__DIR__), '/') . '/' . ltrim($att['token'] ?? $att['path'] ?? '', '/')) : '';
            if ($absPath && file_exists($absPath)) {
                $mail->addAttachment($absPath, $att['name'] ?? basename($absPath));
            }
        }

        $mail->send();
        return ['status' => 'sent', 'error' => null, 'smtp_message_id' => $generatedMsgId];
    } catch (PHPMailer\PHPMailer\Exception $e) {
        if (function_exists('writeLog')) writeLog('PHPMailer: ' . $e->getMessage(), 'ERROR');
        return ['status' => 'failed', 'error' => $e->getMessage()];
    }
}

/**
 * Shared cURL helper for Twilio REST API calls.
 */
function _twilio_curl_post(string $url, array $fields, string $sid, string $token): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST,           true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_USERPWD,        $sid . ':' . $token);
    curl_setopt($ch, CURLOPT_POSTFIELDS,     http_build_query($fields));
    curl_setopt($ch, CURLOPT_TIMEOUT,        15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $response  = curl_exec($ch);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        if (function_exists('writeLog')) writeLog('Twilio cURL error: ' . $curlError, 'ERROR');
        return ['status' => 'failed', 'error' => 'cURL error: ' . $curlError];
    }

    $decoded = json_decode($response, true);

    if ($httpCode === 201) {
        return ['status' => 'sent', 'error' => null, 'sid' => $decoded['sid'] ?? null];
    }

    $errMsg = $decoded['message'] ?? ('Twilio HTTP ' . $httpCode);
    if (function_exists('writeLog')) writeLog("Twilio error ({$httpCode}): {$errMsg}", 'ERROR');
    return ['status' => 'failed', 'error' => $errMsg];
}

/**
 * Normalise a phone number to E.164 format.
 * UK: 07xxxxxxxxx (11 digits) → +447xxxxxxxxx
 */
function messenger_normalise_e164(string $phone): string {
    $clean = preg_replace('/[^\d+]/', '', $phone);
    if (substr($clean, 0, 1) === '0' && strlen($clean) === 11) {
        $clean = '+44' . substr($clean, 1);
    }
    if (substr($clean, 0, 1) !== '+') {
        $clean = '+' . $clean;
    }
    return $clean;
}

/**
 * Encrypt a credential string for storage in the DB.
 */
function encrypt_credential(string $plain): string {
    if (empty($plain)) return '';
    $key = defined('APP_ENCRYPTION_KEY') ? APP_ENCRYPTION_KEY : 'fallback_key';
    $iv  = substr(md5($key), 0, 16);
    return base64_encode(openssl_encrypt($plain, 'AES-256-CBC', $key, 0, $iv));
}

/**
 * Decrypt a credential string retrieved from the DB.
 */
function decrypt_credential(string $enc): string {
    if (empty($enc)) return '';
    $key = defined('APP_ENCRYPTION_KEY') ? APP_ENCRYPTION_KEY : 'fallback_key';
    $iv  = substr(md5($key), 0, 16);
    $dec = openssl_decrypt(base64_decode($enc), 'AES-256-CBC', $key, 0, $iv);
    return $dec === false ? '' : $dec;
}

/**
 * Build SMTP credential array from a crm_users.mail_settings JSON string.
 * Returns null if SMTP is not configured for this user.
 */
function smtp_creds_from_mail_settings(?string $mailSettingsJson, string $displayName = ''): ?array {
    if (empty($mailSettingsJson)) return null;
    $s = json_decode($mailSettingsJson, true);
    if (empty($s['smtp_host']) || empty($s['smtp_username'])) return null;
    return [
        'host'       => $s['smtp_host'],
        'port'       => (int)($s['smtp_port'] ?? 465),
        'username'   => $s['smtp_username'],
        'password'   => decrypt_credential($s['smtp_password'] ?? ''),
        'encryption' => $s['smtp_encryption'] ?? 'ssl',
        'from_email' => $s['smtp_username'],
        'from_name'  => $displayName ?: 'B2B Growth Expo',
    ];
}
