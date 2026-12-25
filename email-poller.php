<?php
/**
 * IMAP Email Poller — background cron script, mirrors the poll_imap web handler
 *
 * Cron entry (every 5 minutes):
 *   *\/5 * * * * /Applications/XAMPP/xamppfiles/bin/php /Applications/XAMPP/xamppfiles/htdocs/company_crm/email-poller.php >> /tmp/crm_imap_poller.log 2>&1
 *
 * Polls INBOX + Sent folder for every staff user that has IMAP configured.
 * Uses the same imap_synced flag logic as the web handler:
 *   - First run (imap_synced=false): fetch ALL historical messages
 *   - Subsequent runs: fetch last 7 days only (fast incremental)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

@set_time_limit(300);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib/messaging.php';

if (!extension_loaded('imap')) {
    writeLog('email-poller: PHP IMAP extension not loaded — aborting', 'ERROR');
    exit(1);
}

/** @var CRMDatabase $db — auto-instantiated by db.php */

$users = $db->fetchAll(
    "SELECT id, email, first_name, last_name, mail_settings
     FROM crm_users
     WHERE mail_settings IS NOT NULL AND mail_settings != ''"
);

$totalProcessed = 0;
$totalImported  = 0;

// ── Body decode helpers ────────────────────────────────────────────────────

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

$inlineImages    = [];
$fileAttachments = [];
$attDir          = __DIR__ . '/uploads/email-attachments';

$walkParts = null;
$walkParts = function($imap, int $n, array $parts, string $pfx, string &$plain, string &$html)
    use (&$walkParts, $decodeBody, $getCharset, &$inlineImages, &$fileAttachments, $attDir): void {
    foreach ($parts as $i => $part) {
        $sec  = $pfx === '' ? (string)($i + 1) : ($pfx . '.' . ($i + 1));
        $type = (int)($part->type ?? 9);
        $disp = strtolower($part->disposition ?? '');
        $cid  = !empty($part->id) ? trim($part->id, '<> ') : null;

        $filename = null;
        foreach (($part->dparameters ?? []) as $dp) {
            if (strtolower($dp->attribute) === 'filename') { $filename = $dp->value; break; }
        }
        if (!$filename) {
            foreach (($part->parameters ?? []) as $p) {
                if (strtolower($p->attribute) === 'name') { $filename = $p->value; break; }
            }
        }

        if ($type === 0) {
            $text = $decodeBody((string)@imap_fetchbody($imap, $n, $sec), (int)($part->encoding ?? 0));
            $cs   = $getCharset($part);
            if ($cs && $cs !== 'UTF-8') $text = @mb_convert_encoding($text, 'UTF-8', $cs) ?: $text;
            strtolower($part->subtype ?? '') === 'html' ? ($html .= $text) : ($plain .= $text);

        } elseif ($type === 5 && $cid) {
            $raw = (string)@imap_fetchbody($imap, $n, $sec);
            $enc = (int)($part->encoding ?? 0);
            $b64 = ($enc === 3)
                ? str_replace(["\r","\n"," "], '', $raw)
                : base64_encode($decodeBody($raw, $enc));
            $mime = 'image/' . strtolower($part->subtype ?? 'jpeg');
            $inlineImages[$cid] = 'data:' . $mime . ';base64,' . $b64;

        } elseif ($disp === 'attachment' && $filename) {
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

// ── Main loop: one IMAP session per user ───────────────────────────────────

foreach ($users as $user) {
    $s = !empty($user['mail_settings'])
        ? (json_decode($user['mail_settings'], true) ?: [])
        : [];

    if (empty($s['imap_host']) || empty($s['imap_username']) || empty($s['imap_password'])) continue;

    $imapHost   = $s['imap_host'];
    $imapPort   = (int)($s['imap_port'] ?? 993);
    $imapFolder = $s['imap_folder'] ?? 'INBOX';
    $imapUser   = $s['imap_username'];
    $imapPass   = decrypt_credential($s['imap_password']);
    $userEmail  = $user['email'];

    if (empty($imapPass)) continue;

    $mailbox = '{' . $imapHost . ':' . $imapPort . '/imap/ssl/novalidate-cert}' . $imapFolder;
    $imap    = @imap_open($mailbox, $imapUser, $imapPass, 0, 1, ['DISABLE_AUTHENTICATOR' => 'GSSAPI']);
    if (!$imap) {
        writeLog("email-poller: IMAP connect failed for {$userEmail}: " . imap_last_error(), 'WARN');
        continue;
    }

    $totalProcessed++;
    $imported  = 0;
    $isSynced  = !empty($s['imap_synced']);
    $searchStr = $isSynced ? ('SINCE ' . date('d-M-Y', strtotime('-7 days'))) : 'ALL';

    // ── INBOX (received) ───────────────────────────────────────────────────
    $uids = @imap_search($imap, $searchStr, SE_UID) ?: [];
    rsort($uids);

    foreach ($uids as $uid) {
        if ($db->fetchOne("SELECT 1 FROM crm_messages WHERE imap_uid=? AND direction='received' LIMIT 1", [$uid])) continue;

        $msgNum = @imap_msgno($imap, $uid);
        if (!$msgNum) continue;

        $header  = @imap_headerinfo($imap, $msgNum);
        if (!$header) continue;
        $fromObj = $header->from[0] ?? null;
        if (!$fromObj) continue;

        $fromEmail = strtolower(trim(($fromObj->mailbox ?? '') . '@' . ($fromObj->host ?? '')));
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) continue;
        if ($fromEmail === strtolower($imapUser)) continue;

        $lead = $db->fetchOne("SELECT email FROM crm_leads WHERE LOWER(email)=? LIMIT 1", [$fromEmail]);

        // Try In-Reply-To / References thread matching
        if (!$lead) {
            $rawHdr = @imap_fetchheader($imap, $msgNum) ?: '';
            $threadMsgIds = [];
            if (preg_match('/^In-Reply-To:\s*(.+)$/mi', $rawHdr, $hm))
                preg_match_all('/<[^>]+>/', $hm[1], $idm) && ($threadMsgIds = array_merge($threadMsgIds, $idm[0]));
            if (preg_match('/^References:\s*([\s\S]+?)(?=\r?\n\S|\z)/mi', $rawHdr, $hm))
                preg_match_all('/<[^>]+>/', $hm[1], $idm) && ($threadMsgIds = array_merge($threadMsgIds, $idm[0]));
            foreach (array_unique($threadMsgIds) as $tid) {
                $tMsg = $db->fetchOne("SELECT lead_email FROM crm_messages WHERE smtp_message_id=? LIMIT 1", [trim($tid)]);
                if ($tMsg) { $lead = ['email' => $tMsg['lead_email']]; break; }
            }
        }

        // Auto-create contact if still not found
        if (!$lead) {
            $name = !empty($fromObj->personal) ? @imap_utf8((string)$fromObj->personal) : explode('@', $fromEmail)[0];
            if (!$db->fetchOne("SELECT 1 FROM crm_leads WHERE LOWER(email)=? LIMIT 1", [$fromEmail]))
                $db->execute("INSERT INTO crm_leads (email, lead_name, lead_source) VALUES (?,?,'Email')", [$fromEmail, $name]);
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

        if ($html && $inlineImages) {
            foreach ($inlineImages as $cid => $dataUri) {
                $html = str_replace('cid:' . $cid, $dataUri, $html);
            }
        }

        $body       = !empty($html) ? $html : ($plain ?: '[No readable content]');
        $isHtml     = !empty($html) ? 1 : 0;
        $subject    = ($header->subject ?? '') !== '' ? imap_utf8($header->subject) : null;
        $msgId      = !empty($header->message_id) ? trim($header->message_id) : null;
        $attachJson = !empty($fileAttachments) ? json_encode($fileAttachments) : null;

        $db->execute(
            "INSERT INTO crm_messages
                (lead_email, direction, channel, body, sent_by, delivery_status, imap_uid, is_html, subject, is_read, smtp_message_id, folder, for_user_email, attachments)
             VALUES (?, 'received', 'email', ?, ?, 'log_only', ?, ?, ?, 0, ?, 'inbox', ?, ?)",
            [$lead['email'], $body, $fromEmail, $uid, $isHtml, $subject, $msgId, $userEmail, $attachJson]
        );

        // Notification (incremental only — don't flood on initial full sync)
        if ($isSynced) {
            $leadName = $db->fetchOne("SELECT COALESCE(lead_name,email) AS n FROM crm_leads WHERE LOWER(email)=? LIMIT 1", [$lead['email']])['n'] ?? $fromEmail;
            $db->execute(
                "INSERT INTO crm_notifications (for_user_email, type, title, body, data) VALUES (?,?,?,?,?)",
                [$userEmail, 'email_reply', "New email from {$leadName}", "{$leadName} sent you an email.", json_encode(['lead_email' => $lead['email']])]
            );
        }

        $imported++;
        writeLog("email-poller: inbox ← {$fromEmail} → {$lead['email']} (user {$userEmail})", 'INFO');
    }

    // ── Sent folder ────────────────────────────────────────────────────────
    $serverPath     = '{' . $imapHost . ':' . $imapPort . '/imap/ssl/novalidate-cert}';
    $sentFolderFull = null;
    $allBoxes       = @imap_list($imap, $serverPath, '*') ?: [];
    foreach ($allBoxes as $box) {
        $name = strtolower(str_replace($serverPath, '', $box));
        if (in_array($name, ['inbox.sent', 'sent', 'sent items', 'sent messages'])) {
            $sentFolderFull = $box;
            break;
        }
    }

    if ($sentFolderFull && @imap_reopen($imap, $sentFolderFull)) {
        $sentUids = @imap_search($imap, $searchStr, SE_UID) ?: [];
        foreach ($sentUids as $sUid) {
            if ($db->fetchOne("SELECT 1 FROM crm_messages WHERE imap_uid=? AND direction='sent' AND delivery_status='log_only' LIMIT 1", [$sUid])) continue;

            $sMsgNum = @imap_msgno($imap, $sUid);
            if (!$sMsgNum) continue;
            $sHeader = @imap_headerinfo($imap, $sMsgNum);
            if (!$sHeader) continue;

            $sMsgId = !empty($sHeader->message_id) ? trim($sHeader->message_id) : null;
            if ($sMsgId && $db->fetchOne("SELECT 1 FROM crm_messages WHERE smtp_message_id=? AND direction='sent' LIMIT 1", [$sMsgId])) continue;

            $toObj   = $sHeader->to[0] ?? null;
            if (!$toObj) continue;
            $toEmail = strtolower(trim(($toObj->mailbox ?? '') . '@' . ($toObj->host ?? '')));
            if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL) || $toEmail === strtolower($imapUser)) continue;

            $toLead = $db->fetchOne("SELECT email FROM crm_leads WHERE LOWER(email)=? LIMIT 1", [$toEmail]);
            if (!$toLead) {
                $toName = !empty($toObj->personal) ? @imap_utf8((string)$toObj->personal) : explode('@', $toEmail)[0];
                $db->execute("INSERT INTO crm_leads (email, lead_name, lead_source) VALUES (?,?,'Email')", [$toEmail, $toName]);
                $toLead = ['email' => $toEmail];
            }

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

            $sBody    = !empty($sHtml) ? $sHtml : ($sPlain ?: '[No readable content]');
            $sIsHtml  = !empty($sHtml) ? 1 : 0;
            $sSubj    = ($sHeader->subject ?? '') !== '' ? imap_utf8($sHeader->subject) : null;
            $sAttJson = !empty($fileAttachments) ? json_encode($fileAttachments) : null;

            $db->execute(
                "INSERT INTO crm_messages
                    (lead_email, direction, channel, body, sent_by, delivery_status, imap_uid, is_html, subject, is_read, smtp_message_id, folder, for_user_email, attachments)
                 VALUES (?, 'sent', 'email', ?, ?, 'log_only', ?, ?, ?, 1, ?, 'sent', ?, ?)",
                [$toLead['email'], $sBody, $userEmail, $sUid, $sIsHtml, $sSubj, $sMsgId, $userEmail, $sAttJson]
            );
            $imported++;
            writeLog("email-poller: sent → {$toEmail} (user {$userEmail})", 'INFO');
        }
    }

    imap_close($imap);

    // Mark synced after first full run
    if (!$isSynced) {
        $s['imap_synced'] = true;
        $db->execute("UPDATE crm_users SET mail_settings=? WHERE id=?", [json_encode($s), $user['id']]);
    }

    $totalImported += $imported;
}

writeLog("email-poller: checked {$totalProcessed} mailboxes, imported {$totalImported} messages", 'INFO');
echo "[" . date('Y-m-d H:i:s') . "] email-poller: checked {$totalProcessed} mailboxes, imported {$totalImported} messages\n";
exit(0);
