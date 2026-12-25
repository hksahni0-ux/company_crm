# B2B Growth Expo CRM - Implementation Guide

## 📁 File Structure Overview

```
/crm/
├── db.php                  # Database connection & schema
├── index.php               # Dual login gateway (Staff/Customer)
├── webhook-processor.php   # Webhook handler & data automation
├── staff-dashboard.php     # [To be created by you]
├── customer-profile.php    # [To be created by you]
├── register.php            # [To be created by you]
└── config.php              # [Optional: centralized config]
```

---

## 🔧 CONFIGURATION REQUIRED

### 1. **db.php Setup**

Edit the database credentials (lines 12-15):
```php
private $host = 'localhost';           // Your MySQL host
private $db_name = 'b2bgrowth_crm';    // Your database name
private $username = 'crm_user';        // MySQL user
private $password = 'secure_password_change_me';  // MySQL password
```

**Create these tables in your MySQL database:**

Run the provided schema file to create or update the CRM schema:

```sql
SOURCE crm_schema.sql;
```

This file builds a unified `crm_leads` table and role-specific views for:
- `crm_leads_exhibitors`
- `crm_leads_speakers`
- `crm_leads_investors`
- `crm_leads_sponsors`

---

### 2. **index.php Setup**

✅ **No configuration needed** - ready to use immediately
- Supports responsive modern design
- Automatic role-based redirects
- Session security with regeneration

**Note:** Requires `staff-dashboard.php` and `customer-profile.php` to exist

---

### 3. **webhook-processor.php Setup**

Edit the webhook secret (line 15):
```php
$webhook_secret = 'your_webhook_secret_key_change_me';
```

Edit email recipients (line 193):
```php
$staff_email = 'team@b2bgrowthexpo.com'; // Change to your staff email
```

Update email sender address (lines 219-222):
```php
$headers .= "From: noreply@b2bgrowthexpo.com\r\n";
$headers .= "Reply-To: support@b2bgrowthexpo.com\r\n";
```

---

## 📡 Webhook Integration

### **How to trigger the webhook:**

**From Web Forms, Eventbrite, or Meta Ads:**

**Endpoint:** `https://b2bgrowthexpo.com/crm/webhook-processor.php?secret=your_webhook_secret_key_change_me`

**Method:** POST

**Payload (JSON):**
```json
{
    "secret": "your_webhook_secret_key_change_me",
    "first_name": "John",
    "last_name": "Doe",
    "email": "john@example.com",
    "mobile": "+1-234-567-8900",
    "company_name": "Tech Corp",
    "designation": "CEO",
    "lead_source": "Eventbrite",
    "interested_in": "Software Solutions",
    "comments": "Interested in partnership",
    "company_linkedin_page": "https://linkedin.com/company/techcorp",
    "personal_linkedin_page": "https://linkedin.com/in/johndoe",
    "assigned_to": "sales_team"
}
```

---

## 🎯 Automation Logic Implemented

### **1. Duplicate Detection**
- Checks if email exists in database
- If duplicate: appends "[SYSTEM: Duplicate entry caught]" to comments
- Stops further processing

### **2. Sunday Bypass**
- Calculates `next_followup` as Tomorrow
- If Tomorrow = Sunday → shifts to Monday automatically

### **3. Status Color Codes**
| Status | Trigger | Color | Action |
|--------|---------|-------|--------|
| Meeting Booked | `meeting_booked = 1` | Yellow | Staff notification email sent |
| Happy to Proceed | Comments contain "Happy to Proceed" | Light Green (#90EE90) | Automated encouragement email sent |
| Confirmed | Comments contain "Confirmed" | Dark Green (#228B22) | Confirmation email sent + **future emails disabled** |
| Default | All other cases | Default | Welcome sequence email sent |

### **4. Email Automation**
- ✅ Default welcome email sent on lead creation
- ✅ "Happy to Proceed" triggered email
- ✅ "Confirmed" final email + automation shutdown
- ✅ Meeting booked staff notifications

---

## 🔐 Security Features Implemented

✅ **Password Security**: BCRYPT hashing (PASSWORD_BCRYPT)
✅ **SQL Injection Prevention**: Prepared statements with PDO
✅ **Session Security**: Session regeneration on login
✅ **Input Sanitization**: HTML encoding and validation
✅ **Webhook Authentication**: Secret key verification
✅ **Email Validation**: Using PHP's FILTER_VALIDATE_EMAIL
✅ **HTTPS Ready**: Works with SSL certificates

---

## 📝 Database Methods Available

### In `db.php`:

```php
// Insert new lead
$db->insertLead($data);

// Check if email exists
$db->emailExists($email);

// Get lead by email
$db->getLeadByEmail($email);

// Update lead by email
$db->updateLeadByEmail($email, $data);

// Get user by username (staff login)
$db->getUserByUsername($username);

// Get user by email (customer login)
$db->getUserByEmail($email);

// Update status color
$db->updateStatusColor($email, $color);

// Disable email automation
$db->disableEmailAutomation($email);

// Append comment
$db->appendComment($email, $comment);

// Get all leads with pagination
$db->getAllLeads($page, $limit);

// Get leads assigned to staff
$db->getLeadsByAssignedTo($username, $page, $limit);
```

---

## 🚀 Deployment Checklist

- [ ] Upload all files to `/public_html/crm/` (or your web root)
- [ ] Update database credentials in `db.php` (lines 12-15)
- [ ] Change webhook secret in `webhook-processor.php` (line 15)
- [ ] Update email addresses in `webhook-processor.php`
- [ ] Create MySQL tables using provided SQL schema
- [ ] Ensure WordPress server supports PDO MySQL
- [ ] Set proper file permissions (644 for PHP files, 755 for directories)
- [ ] Test webhook endpoint with sample payload
- [ ] Create `staff-dashboard.php` and `customer-profile.php` files
- [ ] Test login flows (Staff and Customer)
- [ ] Verify email sending is configured on server
- [ ] Enable HTTPS for secure transmission

---

## 📧 Email Configuration

If emails are not sending, check:

1. **Server Mail Configuration**: Ensure `php.ini` has mail settings:
   ```ini
   mail.add_x_header = On
   sendmail_path = "/usr/sbin/sendmail -t -i"
   ```

2. **Alternative**: Use SwiftMailer or SMTP (add to webhook-processor.php):
   ```php
   // Using SMTP library would go here
   // For now, PHP's native mail() is used
   ```

3. **Test Email**:
   ```php
   mail("test@example.com", "Test", "This is a test", "From: noreply@b2bgrowthexpo.com");
   ```

---

## 🧪 Testing Instructions

### Test 1: Duplicate Detection
```bash
curl -X POST "https://b2bgrowthexpo.com/crm/webhook-processor.php?secret=YOUR_SECRET" \
  -H "Content-Type: application/json" \
  -d '{
    "first_name": "John",
    "last_name": "Doe",
    "email": "duplicate@test.com",
    "company_name": "Test Corp",
    "mobile": "+1-234-567-8900"
  }'
```

Send twice. Second should return `"status": "duplicate"`.

### Test 2: Login Flow
1. Navigate to `https://b2bgrowthexpo.com/crm/index.php`
2. Select "Staff Login" → enter credentials
3. Should redirect to `staff-dashboard.php`
4. Select "Lead Portal" → enter email → should redirect to `customer-profile.php`

### Test 3: Sunday Bypass
Create a webhook request on Friday evening. Verify `next_followup` is set to Monday (not Sunday).

---

## 📞 Support & Debugging

Check error logs:
```bash
tail -f /var/www/html/error.log
```

Enable error reporting in db.php:
```php
ini_set('display_errors', 1);
error_reporting(E_ALL);
```

---

## 🎨 Next Steps

Create these additional files:

1. **staff-dashboard.php** - Display all leads, filters, status updates
2. **customer-profile.php** - Allow leads to update profile, upload pic, download photos
3. **register.php** - Staff registration form (admin approval required)
4. **.htaccess** - Rewrite rules and security headers

---

**Generated**: May 22, 2026
**System**: B2B Growth Expo CRM v1.0
**Author**: Principal Full-Stack Developer
