# 🚀 B2B Growth Expo CRM System - Complete Documentation

## 📋 Table of Contents
1. [Overview](#overview)
2. [File Structure](#file-structure)
3. [Installation & Setup](#installation--setup)
4. [Features](#features)
5. [User Workflows](#user-workflows)
6. [Staff Dashboard Guide](#staff-dashboard-guide)
7. [API & Webhook Integration](#api--webhook-integration)
8. [Security](#security)
9. [Troubleshooting](#troubleshooting)

---

## Overview

This is a **production-ready CRM system** for B2B Growth Expo built with pure PHP and MySQL. The system supports:

- 🔐 **Dual-role login** (Staff + Customer/Lead portal)
- 📊 **Advanced lead management** with color-coding and sorting
- 🎯 **Automated email sequences** based on lead status
- 📱 **Real-time AJAX interactions** for quick updates
- 📝 **Webhook automation** for form submissions and event registrations
- ✅ **Duplicate detection** and smart follow-up date calculation
- 🔔 **Status notifications** and automated workflows

---

## File Structure

```
/crm/
├── index.php                 # Dual login gateway (Staff/Customer)
├── db.php                    # Database connection & schema
├── config.php                # Configuration & helper functions
├── staff-dashboard.php       # ⭐ Staff lead management dashboard
├── customer-profile.php      # Customer portal for leads
├── webhook-processor.php     # Webhook handler for data automation
├── webhook-test.php          # Testing interface
├── register.php              # Staff registration form
├── logout.php                # Session termination
├── .htaccess                 # Apache security & rewrite rules
├── SETUP_GUIDE.md           # Detailed setup instructions
└── uploads/
    └── profiles/            # Profile picture storage
```

---

## Installation & Setup

### Step 1: Database Configuration
Edit `config.php`:
```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'b2bgrowth_crm');
define('DB_USER', 'crm_user');
define('DB_PASS', 'secure_password_change_me');
```

### Step 2: Create Database Tables
Run the SQL schema migration file `crm_schema.sql` in your MySQL admin. It creates a unified `crm_leads` table and role-specific views for exhibitors, speakers, pitch investors, and sponsors & partners:

```sql
SOURCE crm_schema.sql;
```

### Step 3: Upload Files
```bash
scp -r /path/to/crm/* user@b2bgrowthexpo.com:/public_html/crm/
```

### Step 4: Set Permissions
```bash
chmod 755 /public_html/crm/
chmod 644 /public_html/crm/*.php
mkdir -p /public_html/crm/uploads/profiles
chmod 755 /public_html/crm/uploads/
```

### Step 5: Create First Staff User
Insert directly into database:
```sql
INSERT INTO crm_users (username, email, password_hash, role, is_active)
VALUES ('admin', 'admin@b2bgrowthexpo.com', '$2y$10$...', 'admin', 1);
```

Or use the registration form: `/crm/register.php`

---

## Features

### 🔐 Security Layer
✅ BCRYPT password hashing  
✅ SQL injection prevention (prepared statements)  
✅ Session fixation protection  
✅ CSRF token support  
✅ Input sanitization  
✅ Webhook secret validation  
✅ Role-based access control  

### 📊 Staff Dashboard Features

#### 1. **Summary Statistics** (Top of page)
- Total Leads count
- Meeting Booked count
- Happy to Proceed count
- Confirmed count

#### 2. **Advanced Data Sorting**
Leads are automatically sorted by:
1. **Show status** (alphabetically)
2. **Color priority** (Confirmed → Happy → Booked → Default → Not Interested)
3. **Lead Date** (newest first within each group)

#### 3. **Row Color Coding**
| Color | Trigger | Meaning |
|-------|---------|---------|
| 🔴 Red | "not available" or "not interested" in comments | Lead not interested |
| 🟢 Dark Green | "Confirmed" in comments | Deal closed |
| 🟢 Light Green | "Happy to Proceed" in comments | Moving forward |
| 🟡 Yellow | `meeting_booked = 1` | Meeting scheduled |
| ⚪ White | Default | Normal pipeline |

#### 4. **Quick Interaction Buttons**
Each row has inline buttons:
- **+1 Call** - Increment call count
- **+1 Email** - Increment email count & set email sent date
- **+1 WhatsApp** - Increment WhatsApp count
- **+1 LinkedIn** - Increment LinkedIn count
- **✏️ Note** - Add/edit comments
- **📅 Book** - Toggle meeting booked status

All button clicks trigger AJAX requests → instant database updates without page refresh.

#### 5. **Responsive Table**
- Horizontally scrollable on mobile
- Sticky headers
- All 15+ Excel columns visible
- Phone number truncation
- Comment preview with tooltips

### 🎯 Webhook Automation

The webhook processor (`webhook-processor.php`) handles:

1. **Duplicate Detection**
   - Checks if email exists
   - Appends "[SYSTEM: Duplicate entry caught]"
   - Stops processing

2. **Sunday Bypass**
   - Calculates `next_followup` as Tomorrow
   - If Tomorrow = Sunday → shifts to Monday

3. **Automated Status Emails**
   - Default: Welcome sequence
   - Happy to Proceed: Encouragement email
   - Confirmed: Confirmation email + disable all future emails
   - Meeting Booked: Staff notification email

### 📱 Customer Portal

Leads can:
- ✏️ Update profile (company, designation, mobile, LinkedIn)
- 📸 Upload profile picture
- 📊 View campaign statistics
- 📅 See next follow-up date
- 📥 Download event materials
- 📧 Contact support

---

## User Workflows

### 👤 **Staff Login Workflow**

1. Navigate to `https://b2bgrowthexpo.com/crm/`
2. Select "Staff Login"
3. Enter username and password
4. ✅ Redirected to `/staff-dashboard.php`
5. View all leads in one dashboard
6. Click buttons to manage interactions
7. Add notes to leads
8. Track follow-up dates

### 🎯 **Lead Registration Workflow**

1. Lead submits form on website (Eventbrite, Meta Ads, etc.)
2. Webhook triggered → `/webhook-processor.php`
3. **Duplicate check**: If email exists, flag and stop
4. **Calculate next follow-up**: Tomorrow or Monday if Sunday
5. **Color code**: Based on comments or meeting status
6. **Send email**: Automated sequence based on status
7. **Create lead**: Inserted into CRM
8. **Staff notification**: If meeting booked
9. Lead receives email with portal link
10. Lead can login and manage profile

### 🔄 **Staff Follow-up Workflow**

1. Staff views dashboard
2. Finds leads by color-coding
3. Clicks interaction buttons (+1 Call, +1 Email, etc.)
4. Adds notes in modal
5. System recalculates next_followup (Sunday bypass applies)
6. Toggle meeting booked → changes to Yellow + sends notification
7. Update comments with "Happy to Proceed" → turns Light Green
8. Update comments with "Confirmed" → turns Dark Green + disables emails
9. Update comments with "not interested" → turns Red + disables emails

---

## Staff Dashboard Guide

### Access the Dashboard
```
https://b2bgrowthexpo.com/crm/index.php
→ Select "Staff Login"
→ Enter credentials
→ Redirected to /staff-dashboard.php
```

### Dashboard Sections

#### Top Navigation
- CRM Name/Logo (left)
- Current username (right)
- Logout button (right)

#### Statistics Cards (4 cards)
Shows key metrics updated in real-time.

#### Main Lead Table
**Columns (left to right):**
1. **Assigned To** - Staff member assigned
2. **Lead Source** - Where lead came from
3. **Name** - First & Last name (bold)
4. **Mobile** - Contact number
5. **Email** - Clickable email link
6. **Company** - Company name
7. **Show** - Active/Inactive badge
8. **Next Follow-up** - Bold scheduled date
9. **Calls** - +1 button with count
10. **Emails** - +1 button with count
11. **WhatsApp** - +1 button with count
12. **LinkedIn** - +1 button with count
13. **Status** - Color badge
14. **Actions** - Note & Meeting buttons
15. **Comments** - Preview text with tooltip

### Using Interaction Buttons

**Click "+1 Call":**
```
Button loading → Database updated → Count incremented → Next followup recalculated
✅ Toast notification → Done (no refresh needed)
```

**Click "✏️ Note":**
```
Modal opens → Type comment → Click "Save Note"
Database updated → Row color changes if needed → Modal closes
✅ Toast notification
```

**Click "📅 Book":**
```
Button loading → meeting_booked toggled (0→1 or 1→0)
If 1: Row turns Yellow + staff email sent
Button text changes → ✅ Done
```

### Sorting & Organization

Leads are **automatically sorted** by:
1. Show status (top priority)
2. Status/Color group (Confirmed first, then Happy, then Booked, etc.)
3. Lead date (newest first)

**No manual sorting needed** - refresh to see updated order.

### Color Meanings at a Glance

| Color | Action Required |
|-------|-----------------|
| 🔴 Red | Do NOT follow up (not interested/available) |
| 🟢 Dark Green | ✅ Confirmed - No further emails |
| 🟢 Light Green | ⭐ Interested - Continue nurturing |
| 🟡 Yellow | 📅 Meeting scheduled - Need follow-up |
| ⚪ White | 📝 Default - Regular pipeline |

---

## API & Webhook Integration

### Webhook Endpoint
```
POST https://b2bgrowthexpo.com/crm/webhook-processor.php?secret=YOUR_SECRET_KEY
```

### Required Parameters
```json
{
  "secret": "your_webhook_secret_key_change_me",
  "first_name": "John",
  "last_name": "Doe",
  "email": "john@example.com",
  "mobile": "+1-555-0123",
  "company_name": "Tech Corp",
  "designation": "CEO",
  "lead_source": "Eventbrite",
  "interested_in": "Services"
}
```

### Optional Parameters
```json
{
  "comments": "Interested in partnership",
  "assigned_to": "sales_team",
  "company_linkedin_page": "https://linkedin.com/company/...",
  "personal_linkedin_page": "https://linkedin.com/in/...",
  "pitch_deck_url": "https://..."
}
```

### Response Format
```json
{
  "status": "success|duplicate|error",
  "message": "...",
  "lead_id": 123,
  "next_followup": "2026-05-23",
  "status_color": "default|yellow|light-green|dark-green",
  "email_sent": [...]
}
```

### Test Webhook
Navigate to: `https://b2bgrowthexpo.com/crm/webhook-test.php`

Choose test type and click "Run Test" to see live results.

---

## Security

### Implemented Security Measures
✅ **Password Security**: BCRYPT with PHP_PASSWORD_BCRYPT  
✅ **SQL Protection**: All queries use prepared statements  
✅ **Session Security**: Session regeneration on login  
✅ **Input Validation**: HTML encoding & sanitization  
✅ **Webhook Auth**: Secret key validation  
✅ **HTTPS Ready**: Works with SSL certificates  
✅ **CSRF Protection**: Token generation available  
✅ **Access Control**: Role-based redirects  
✅ **File Permissions**: .htaccess restrictions  
✅ **Error Logging**: Errors logged, not displayed  

### Best Practices

1. **Change all default secrets:**
   - `config.php`: Database password
   - `webhook-processor.php`: Webhook secret
   - Email addresses

2. **Use HTTPS:** Redirect HTTP → HTTPS

3. **Enable error logging:**
   - Set `APP_ENV = 'production'` in `config.php`
   - Monitor `/logs/crm.log`

4. **Regular backups:** Database and uploads folder

5. **Keep PHP updated:** Use PHP 7.4+ for security patches

---

## Troubleshooting

### **Login not working**
- Verify database credentials in `config.php`
- Check if `crm_users` table exists
- Ensure user is set to `is_active = 1`
- Check MySQL error logs

### **Dashboard showing no leads**
- Verify webhook integration is sending data
- Check `crm_leads` table is populated
- Review webhook-test.php for errors
- Check database connection

### **Emails not sending**
- Verify server mail configuration
- Check server error logs: `tail -f /var/log/mail.log`
- Test with: `php -r "mail('test@example.com', 'Test', 'Test');"`
- Configure SMTP if needed (optional)

### **AJAX buttons not working**
- Open browser console (F12)
- Check for JavaScript errors
- Verify `config.php` path is correct
- Ensure session is active

### **File uploads failing**
- Check `/uploads/profiles/` permissions (755)
- Verify upload directory exists
- Check `MAX_UPLOAD_SIZE_MB` in `config.php`
- Review PHP `upload_max_filesize` in `php.ini`

### **Database table structure mismatch**
- Run provided SQL schema again
- Add missing columns with `ALTER TABLE`
- Update table indexes if needed
- Backup before making changes

### **Session timeout / auto logout**
- Increase `SESSION_TIMEOUT` in `config.php`
- Default is 3600 seconds (1 hour)
- Restart session after login

---

## Support & Contact

📧 **Email:** support@b2bgrowthexpo.com  
🌐 **Website:** https://b2bgrowthexpo.com  
📱 **Phone:** [Your Support Number]

---

## Version Info

- **Version:** 1.0.0
- **Release Date:** May 22, 2026
- **PHP Requirement:** 7.4+
- **MySQL Version:** 5.7+
- **License:** Proprietary - B2B Growth Expo

---

## Changelog

### v1.0.0 (May 22, 2026)
- ✅ Initial release
- ✅ Dual-role authentication
- ✅ Advanced lead sorting
- ✅ Color-coded dashboard
- ✅ Real-time AJAX interactions
- ✅ Webhook automation
- ✅ Customer portal
- ✅ Email automation sequences
- ✅ Security hardening

---

**Generated by:** Principal Full-Stack PHP Developer  
**Last Updated:** May 22, 2026
