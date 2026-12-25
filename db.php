<?php
/**
 * CRM Database Connection & Schema Management
 * Production-Ready Secure PDO MySQL Class
 * For: B2B Growth Expo CRM System
 */

class CRMDatabase {
    private $host = 'localhost';
    private $db_name = 'company_crm';
    private $username = 'root';
    private $password = '';
    private $pdo = null;
    private $lastError = null;

    /**
     * DATABASE SCHEMA - Mapped to Excel Tracking Columns
     *
     * Unified `crm_leads` schema supporting all roles and fields from exhibitor,
     * speaker, pitch investor, and sponsor workflows.
     *
     * CREATE TABLE crm_leads (
     *     lead_id INT PRIMARY KEY AUTO_INCREMENT,
     *     assigned_to VARCHAR(100) DEFAULT 'Unassigned',
     *     lead_date DATETIME DEFAULT CURRENT_TIMESTAMP,
     *     lead_source VARCHAR(150) DEFAULT NULL,
     *     first_name VARCHAR(100) DEFAULT NULL,
     *     last_name VARCHAR(100) DEFAULT NULL,
     *     designation VARCHAR(150) DEFAULT NULL,
     *     company_name VARCHAR(200) DEFAULT NULL,
     *     mobile VARCHAR(100) DEFAULT NULL,
     *     email VARCHAR(200) UNIQUE NOT NULL,
     *     show_name VARCHAR(200) DEFAULT NULL,
     *     next_followup DATE DEFAULT NULL,
     *     call_attempt INT DEFAULT 0,
     *     email_count INT DEFAULT 0,
     *     linkedin_count INT DEFAULT 0,
     *     whatsapp_count INT DEFAULT 0,
     *     sms_status VARCHAR(100) DEFAULT NULL,
     *     wa_sms_status VARCHAR(100) DEFAULT NULL,
     *     comments LONGTEXT DEFAULT NULL,
     *     pitch_deck_url VARCHAR(500) DEFAULT NULL,
     *     interested_in VARCHAR(255) DEFAULT NULL,
     *     email_sent_date DATETIME DEFAULT NULL,
     *     reply_status VARCHAR(100) DEFAULT NULL,
     *     company_linkedin VARCHAR(500) DEFAULT NULL,
     *     personal_linkedin VARCHAR(500) DEFAULT NULL,
     *     linkedin_headline VARCHAR(500) DEFAULT NULL,
     *     linkedin_reply VARCHAR(1000) DEFAULT NULL,
     *     linkedin_url VARCHAR(500) DEFAULT NULL,
     *     crm_lead_id VARCHAR(100) DEFAULT NULL,
     *     crm_update DATETIME DEFAULT NULL,
     *     follow_up_count INT DEFAULT 0,
     *     last_follow_up_date DATE DEFAULT NULL,
     *     stand_size VARCHAR(150) DEFAULT NULL,
     *     amount DECIMAL(12,2) DEFAULT 0.00,
     *     eventbrite_update VARCHAR(100) DEFAULT NULL,
     *     exhibitor_mis VARCHAR(100) DEFAULT NULL,
     *     welcome_email VARCHAR(100) DEFAULT NULL,
     *     welcome_msg VARCHAR(100) DEFAULT NULL,
     *     canva_update VARCHAR(100) DEFAULT NULL,
     *     website_update VARCHAR(100) DEFAULT NULL,
     *     social_media_post VARCHAR(100) DEFAULT NULL,
     *     payment_status VARCHAR(100) DEFAULT NULL,
     *     whatsapp_permission TINYINT(1) DEFAULT 1,
     *     workflow_identifier VARCHAR(150) DEFAULT NULL,
     *     every_catch_crm LONGTEXT DEFAULT NULL,
     *     status_color VARCHAR(50) DEFAULT 'default',
     *     email_automation_disabled INT DEFAULT 0,
     *     sumup_custom_link VARCHAR(500) DEFAULT NULL,
     *     profile_pic_url VARCHAR(500) DEFAULT NULL,
     *     created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
     *     updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
     * );
     */
    /**
     * Constructor - Initialize PDO Connection
     */
    public function __construct() {
        try {
            $dsn = 'mysql:host=' . $this->host . ';dbname=' . $this->db_name . ';charset=utf8mb4';
            
            $this->pdo = new PDO(
                $dsn,
                $this->username,
                $this->password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );

            // Ensure the optional SumUp link field exists for CRM leads.
            $this->ensureColumnExists('crm_leads', 'sumup_custom_link', 'VARCHAR(500) DEFAULT NULL', 'comments');
            $this->ensureColumnExists('crm_leads', 'payment_method', 'VARCHAR(200) DEFAULT NULL', 'amount');
            $this->ensureColumnExists('crm_leads', 'company_website', 'VARCHAR(500) DEFAULT NULL', 'company_linkedin');

            // Ensure messenger conversation table exists.
            $this->ensureMessagesTable();

            // Ensure notification + reassignment tables exist.
            $this->ensureNotificationTables();

            // Per-user mail settings (SMTP + IMAP) stored as a single JSON blob.
            $this->ensureColumnExists('crm_users', 'mail_settings', 'TEXT DEFAULT NULL', 'profile_photo');
            $this->ensureColumnExists('crm_users', 'email_signature', 'TEXT DEFAULT NULL', 'mail_settings');
        } catch (PDOException $e) {
            die('Database Connection Failed: ' . $e->getMessage());
        }
    }

    private function ensureMessagesTable() {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `crm_messages` (
            `message_id` INT PRIMARY KEY AUTO_INCREMENT,
            `lead_email` VARCHAR(200) NOT NULL,
            `direction` ENUM('sent','received') NOT NULL DEFAULT 'sent',
            `channel` ENUM('whatsapp','sms','email','note') NOT NULL DEFAULT 'note',
            `body` LONGTEXT NOT NULL,
            `sent_by` VARCHAR(100) DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_lead_email` (`lead_email`),
            INDEX `idx_created_at` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->ensureColumnExists(
            'crm_messages',
            'delivery_status',
            "ENUM('pending','sent','delivered','failed','log_only') NOT NULL DEFAULT 'pending'",
            'sent_by'
        );
        $this->ensureColumnExists(
            'crm_messages',
            'imap_uid',
            'INT UNSIGNED DEFAULT NULL',
            'delivery_status'
        );
        $this->ensureColumnExists(
            'crm_messages',
            'is_read',
            'TINYINT(1) NOT NULL DEFAULT 0',
            'imap_uid'
        );
        $this->ensureColumnExists('crm_messages', 'subject',      'VARCHAR(500) DEFAULT NULL',     'is_read');
        $this->ensureColumnExists('crm_messages', 'cc',           'TEXT DEFAULT NULL',             'subject');
        $this->ensureColumnExists('crm_messages', 'bcc',          'TEXT DEFAULT NULL',             'cc');
        $this->ensureColumnExists('crm_messages', 'to_addresses', 'TEXT DEFAULT NULL',             'bcc');
        $this->ensureColumnExists('crm_messages', 'attachments',  'TEXT DEFAULT NULL',             'to_addresses');
        $this->ensureColumnExists('crm_messages', 'is_html',         'TINYINT(1) NOT NULL DEFAULT 0','attachments');
        $this->ensureColumnExists('crm_messages', 'smtp_message_id', 'VARCHAR(500) DEFAULT NULL',    'is_html');
        $this->ensureColumnExists('crm_messages', 'folder',         "VARCHAR(20) NOT NULL DEFAULT 'inbox'", 'smtp_message_id');
        $this->ensureColumnExists('crm_messages', 'for_user_email', 'VARCHAR(200) DEFAULT NULL',             'folder');
        // One-time migration: mark existing sent emails with folder='sent'
        $this->execute("UPDATE crm_messages SET folder='sent' WHERE direction='sent' AND channel='email' AND folder='inbox'");
        // initiated_by_email distinguishes "taking" (to_user initiated) from "giving" (from_user initiated)
        $this->ensureColumnExists('crm_reassignment_requests', 'initiated_by_email', "VARCHAR(200) NOT NULL DEFAULT ''", 'to_user_name');
    }

    private function ensureNotificationTables() {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `crm_notifications` (
            `notification_id` INT PRIMARY KEY AUTO_INCREMENT,
            `for_user_email`  VARCHAR(200) NOT NULL,
            `type`            ENUM('reassignment_request','reassignment_approved','reassignment_denied','reassignment_admin','email_reply') NOT NULL,
            `title`           VARCHAR(255) NOT NULL,
            `body`            TEXT NOT NULL,
            `data`            TEXT DEFAULT NULL,
            `is_read`         TINYINT(1) NOT NULL DEFAULT 0,
            `created_at`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_notif_user` (`for_user_email`, `is_read`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `crm_reassignment_requests` (
            `request_id`       INT PRIMARY KEY AUTO_INCREMENT,
            `lead_email`       VARCHAR(200) NOT NULL,
            `from_user_email`  VARCHAR(200) NOT NULL,
            `to_user_email`    VARCHAR(200) NOT NULL,
            `to_user_name`     VARCHAR(200) NOT NULL,
            `status`           ENUM('pending','approved','denied') NOT NULL DEFAULT 'pending',
            `requested_at`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `responded_at`     TIMESTAMP NULL DEFAULT NULL,
            INDEX `idx_rr_from` (`from_user_email`, `status`),
            INDEX `idx_rr_lead` (`lead_email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /**
     * Get PDO Connection Instance
     */
    public function getConnection() {
        return $this->pdo;
    }

    /**
     * Prepare & Execute Query
     */
    public function execute($query, $params = []) {
        try {
            $stmt = $this->pdo->prepare($query);
            $stmt->execute($params);
            $this->lastError = null;
            return $stmt;
        } catch (PDOException $e) {
            $this->lastError = $e->getMessage();
            error_log('SQL Error: ' . $e->getMessage());
            return false;
        }
    }

    public function getLastError() {
        return $this->lastError;
    }

    /**
     * Fetch Single Row
     */
    public function fetchOne($query, $params = []) {
        $stmt = $this->execute($query, $params);
        return $stmt ? $stmt->fetch() : null;
    }

    /**
     * Fetch All Rows
     */
    public function fetchAll($query, $params = []) {
        $stmt = $this->execute($query, $params);
        return $stmt ? $stmt->fetchAll() : [];
    }
    /**
     * Insert Lead & Return ID
     */
    public function insertLead($data) {
        // Quote column names to avoid reserved word issues
        $columns = implode(',', array_map(function($k){ return "`" . str_replace("`", "``", $k) . "`"; }, array_keys($data)));
        $placeholders = implode(',', array_fill(0, count($data), '?'));

        $query = "INSERT INTO crm_leads ($columns) VALUES ($placeholders)";
        $stmt = $this->execute($query, array_values($data));

        return $stmt ? $this->pdo->lastInsertId() : false;
    }

    /**
     * Update Lead by Email
     */
    public function updateLeadByEmail($email, $data) {
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($data)));
        $query = "UPDATE crm_leads SET $sets WHERE email = ?";
        
        $params = array_merge(array_values($data), [$email]);
        $stmt = $this->execute($query, $params);
        
        return $stmt ? $stmt->rowCount() : 0;
    }

    /**
     * Check if Email Exists
     */
    public function emailExists($email) {
        $result = $this->fetchOne("SELECT lead_id FROM crm_leads WHERE email = ?", [$email]);
        return $result !== null;
    }

    /**
     * Get Lead by Email
     */
    public function getLeadByEmail($email) {
        $return_data = $this->fetchOne("SELECT * FROM crm_leads WHERE email = ?", [$email]);
        return $return_data ? $return_data : false;
    }

    /**
     * Get User by Email
     */
    public function getUserByEmail($email) {
        $return_data = $this->fetchOne("SELECT * FROM crm_users WHERE LOWER(email) = LOWER(?) LIMIT 1", [$email]);
        return $return_data ? $return_data : false;
    }

    /**
     * Get User by Username
     */
    public function getUserByUsername($username) {
        $return_data = $this->fetchOne("SELECT * FROM crm_users WHERE LOWER(username) = LOWER(?) LIMIT 1", [$username]);
        return $return_data ? $return_data : false;
    }

    /**
     * Update User by Email
     */
    public function updateUserByEmail($email, $data) {
        if (empty($data) || !is_array($data)) {
            return 0;
        }

        // Ensure we only try to update columns that actually exist in the table
        $columns = $this->getTableColumns('crm_users');
        $filtered = [];
        foreach ($data as $k => $v) {
            if (in_array($k, $columns, true)) {
                $filtered[$k] = $v;
            }
        }

        if (empty($filtered)) {
            return 0;
        }

        $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($filtered)));
        $params = array_merge(array_values($filtered), [$email]);

        $stmt = $this->execute("UPDATE crm_users SET $sets WHERE LOWER(email) = LOWER(?)", $params);
        return $stmt ? $stmt->rowCount() : 0;
    }

    /**
     * Return array of column names for a table (cached)
     */
    private $tableColumnsCache = [];
    public function getTableColumns($table) {
        if (isset($this->tableColumnsCache[$table])) {
            return $this->tableColumnsCache[$table];
        }

        try {
            $stmt = $this->pdo->query("DESCRIBE `$table`");
            $cols = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[] = $row['Field'];
            }
            $this->tableColumnsCache[$table] = $cols;
            return $cols;
        } catch (PDOException $e) {
            error_log('Could not fetch table columns for ' . $table . ': ' . $e->getMessage());
            return [];
        }
    }

    public function ensureColumnExists($table, $column, $definition, $afterColumn = null) {
        $columns = $this->getTableColumns($table);
        if (!in_array($column, $columns, true)) {
            $afterClause = $afterColumn ? " AFTER `{$afterColumn}`" : '';
            $query = "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}{$afterClause}";
            $this->execute($query);
            $this->tableColumnsCache = [];
        }
    }

    /**
     * Get Leads by Assigned Staff
     */
    public function getLeadsByAssignedTo($username, $page = 1, $limit = 50) {
        $offset = ($page - 1) * $limit;
        return $this->fetchAll(
            "SELECT * FROM crm_leads WHERE assigned_to = ? ORDER BY created_at DESC LIMIT ? OFFSET ?",
            [$username, $limit, $offset]
        );
    }

    /**
     * Update Lead Status Color
     */
    public function updateStatusColor($email, $color) {
        return $this->updateLeadByEmail($email, ['status_color' => $color]);
    }

    /**
     * Disable Email Automation for Lead
     */
    public function disableEmailAutomation($email) {
        return $this->updateLeadByEmail($email, ['email_automation_disabled' => 1]);
    }

    /**
     * Append Comment to Lead
     */
    public function appendComment($email, $comment) {
        $lead = $this->getLeadByEmail($email);
        if ($lead) {
            $current_comments = $lead['comments'] ?? '';
            $new_comments = $current_comments . "\n[" . date('Y-m-d H:i:s') . "] " . $comment;
            return $this->updateLeadByEmail($email, ['comments' => $new_comments]);
        }
        return false;
    }
        /**
     * Evaluate Status and Colors Based on Comments & Flags
     */
    public function evaluateStatusAndColors($lead) {
        $comments = strtolower($lead['comments'] ?? '');
        $reply_status = strtolower($lead['reply_status'] ?? 'fresh');
        $meeting_booked = intval($lead['meeting_booked'] ?? 0);

        // RED FLAG: Not Interested
        if (strpos($comments, 'not available') !== false || strpos($comments, 'not interested') !== false) {
            return [
                'color' => 'red',
                'label' => 'Not Interested',
                'disable_emails' => true,
                'bg_color' => '#fecaca',
                'text_color' => '#000'
            ];
        }
        // DUPLICATE ENTRY (system tag)
        if (strpos($comments, 'duplicate') !== false || strpos($comments, '[system: duplicate') !== false) {
            return [
                'color' => 'grey',
                'label' => 'Duplicate Entry',
                'disable_emails' => true,
                'bg_color' => '#d1d5db',
                'text_color' => '#000'
            ];
        }

        // DEAL CONFIRMED (previously 'Confirmed')
        if ($reply_status === 'confirmed' || $reply_status === 'deal confirmed' || strpos($comments, 'confirmed') !== false || strpos($comments, 'deal confirmed') !== false) {
            return [
                'color' => 'dark_green',
                'label' => 'Deal Confirmed',
                'disable_emails' => true,
                'bg_color' => '#16a34a',
                'text_color' => '#fff'
            ];
        }

        // QUOTATION SENT (previously 'Happy to Proceed')
        if ($reply_status === 'happy to proceed' || $reply_status === 'quotation sent' || strpos($comments, 'happy to proceed') !== false || strpos($comments, 'quotation sent') !== false) {
            return [
                'color' => 'light_green',
                'label' => 'Quotation Sent',
                'disable_emails' => false,
                'bg_color' => '#d9ead3',
                'text_color' => '#000'
            ];
        }

        // DISCUSSION IN PROGRESS (renamed from 'Contact Initiated')
        if ($reply_status === 'contact initiated' || $reply_status === 'discussion in progress' || strpos($comments, 'contact initiated') !== false || strpos($comments, 'replied') !== false || strpos($comments, 'discussion in progress') !== false) {
            return [
                'color' => 'yellow',
                'label' => 'Discussion in Progress',
                'disable_emails' => false,
                'bg_color' => '#fff2cc',
                'text_color' => '#000'
            ];
        }

        // FRESH / FOLLOWUP INITIATED (default white)
        if ($reply_status === 'fresh' || $reply_status === 'followup initiated' || strpos($comments, 'followup initiated') !== false) {
            return [
                'color' => 'default',
                'label' => 'Fresh',
                'disable_emails' => false,
                'bg_color' => '#ffffff',
                'text_color' => '#000'
            ];
        }

        // Fallback default (white)
        return [
            'color' => 'default',
            'label' => 'Fresh',
            'disable_emails' => false,
            'bg_color' => '#ffffff',
            'text_color' => '#000'
        ];
    }


    /**
     * Calculate Next Follow-up Date with Sunday Bypass
     * Returns tomorrow's date; if tomorrow is Sunday, returns Monday instead
     */
    public function calculateNextFollowupDate() {
        $tomorrow = new DateTime('tomorrow');
        
        // If tomorrow is Sunday (day 0), shift to Monday
        if ($tomorrow->format('w') == 0) {
            $tomorrow->modify('+1 day');
        }
        
        return $tomorrow->format('Y-m-d');
    }

    /**
     * Close Database Connection
     */
    public function __destruct() {
        $this->pdo = null;
    }
}

// Initialize Database Connection Instance for Webhook Processor Engine Injection
$db = new CRMDatabase();
?>
