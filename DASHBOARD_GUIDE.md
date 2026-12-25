# 📊 Staff Dashboard - Complete Feature Guide

## Overview

The **staff-dashboard.php** is the nerve center of your CRM. It displays all leads with advanced sorting, automated color-coding, and real-time AJAX interactions for sales reps.

---

## 🔐 Security & Access

### Authentication Check
The dashboard automatically verifies:
```php
✓ User is logged in ($_SESSION['user_id'] exists)
✓ User role is "staff" ($_SESSION['role'] === 'staff')
✓ If not: Redirects to index.php
```

### Session Management
- Session regeneration on login prevents fixation attacks
- BCRYPT password verification required
- Automatic logout capability with one click

---

## 📈 Dashboard Layout

### Top Navigation Bar
```
Left: 📊 B2B Growth Expo CRM Logo
Right: 👤 Username | Logout Button
```

### Summary Statistics (4 Cards)
| Card | Shows | Updates |
|------|-------|---------|
| 📈 Total Leads | Count of all leads | Real-time from DB |
| 📅 Meeting Booked | Count where `meeting_booked = 1` | Real-time from DB |
| ✅ Happy to Proceed | Count with "Happy to Proceed" in comments | Real-time from DB |
| 🎉 Confirmed | Count with "Confirmed" in comments | Real-time from DB |

### Lead Table (15+ Columns)
Horizontally scrollable on mobile, sticky headers, color-coded rows.

---

## 🔄 Advanced Sorting Algorithm

### SQL Priority Sorting
Leads are fetched and sorted using this exact hierarchy:

**Step 1: Sort by Show Status**
```sql
ORDER BY show_status ASC
```
- Active leads appear first
- Inactive leads at bottom

**Step 2: Group by Color Priority**
```sql
CASE 
    WHEN comments LIKE '%Confirmed%' THEN 1           -- Dark Green: First
    WHEN comments LIKE '%Happy to Proceed%' THEN 2    -- Light Green: Second
    WHEN meeting_booked = 1 THEN 3                    -- Yellow: Third
    WHEN comments LIKE '%not available%' THEN 5       -- Red: Fifth
    ELSE 4                                             -- Default/White: Fourth
END AS color_priority
ORDER BY color_priority ASC
```

**Step 3: Sort by Lead Date (Newest First)**
```sql
ORDER BY lead_date DESC
```
- Within each color group, newest leads appear first

### Final Query Structure
```sql
SELECT * FROM crm_leads
ORDER BY 
    show_status ASC,           -- Primary
    color_priority ASC,        -- Secondary
    lead_date DESC             -- Tertiary
LIMIT 50 OFFSET 0
```

**Result:** Leads automatically grouped by status, with newest prospects at top of each group.

---

## 🎨 Keyword Color-Coding & Red Flags

### Automatic Row Background Colors

#### 🔴 RED - Not Available / Not Interested
```
Trigger: Comments contain "not available" OR "not interested" (case-insensitive)
Background: #fecaca (light red)
Text Color: Black
Meaning: Do NOT send follow-up emails
Action: Email automation automatically disabled
```

**Example Comments:**
- "Lead is not available until next quarter"
- "Not interested at this time"
- "Not available - try again in 6 months"

---

#### 🟢 Dark Green - CONFIRMED
```
Trigger: Comments contain "Confirmed" (case-insensitive)
Background: #16a34a (dark green)
Text Color: White
Meaning: Deal is closed
Action: All automated emails permanently disabled for this lead
```

**Example Comments:**
- "Confirmed for partnership"
- "Confirmed participation"
- "Deal Confirmed"

---

#### 🟢 Light Green - HAPPY TO PROCEED
```
Trigger: Comments contain "Happy to Proceed" (case-insensitive)
Background: #bbf7d0 (light green)
Text Color: Black
Meaning: Lead is interested and moving forward
Action: "Happy to Proceed" automated email triggered
```

**Example Comments:**
- "Happy to Proceed with the partnership"
- "Happy to Proceed - sent signed agreements"
- "Lead is Happy to Proceed"

---

#### 🟡 YELLOW - MEETING BOOKED
```
Trigger: Database field meeting_booked = 1
Background: #fef08a (light yellow)
Text Color: Black
Meaning: Meeting/call is scheduled
Action: Staff notification email triggered immediately
```

**How It's Set:**
1. Staff clicks "📅 Book" button on lead row
2. AJAX request toggles `meeting_booked` to 1
3. Row turns yellow instantly
4. Staff receives notification email

---

#### ⚪ WHITE - DEFAULT
```
Trigger: No color conditions met
Background: #ffffff (white)
Text Color: Black
Meaning: Lead is in normal pipeline
Action: Default welcome email sent on creation
```

---

## 🎯 Table Columns Explained

### Column: Assigned To
Shows which staff member owns this lead.
- Value: Username (default: "Unassigned")
- Sortable: No (pre-sorted by system)

### Column: Lead Source
Where the lead originated.
- Examples: "Eventbrite", "Meta Ads", "Web Form", "LinkedIn"

### Column: Name
Lead's full name (First + Last, in bold).
- Clickable: No
- Editable: Via customer portal

### Column: Mobile
Phone number (truncated if >20 chars).
- Format: Cleaned phone number
- Clickable: No (but copyable)

### Column: Email
Email address as clickable mailto link.
- Clickable: Yes (opens email client)
- Link: `<a href="mailto:...">`

### Column: Company
Company name (if provided).
- Editable: Via customer portal
- Empty: Shows "-"

### Column: Show
Lead visibility status.
- Badge: "✓ Active" or "✗ Inactive"
- From: `show_status` field (1 or 0)

### Column: Next Follow-up
Next scheduled date (bold, format: YYYY-MM-DD).
- Recalculated: After every interaction button click
- Sunday Bypass: Auto-shifts Sunday to Monday
- Format: ISO date (YYYY-MM-DD)

### Column: Calls
Call interaction count with **+1 Call** button.
- Displays: Current count (e.g., "2")
- Button: "+1 (2)" → click to increment
- Updates: Database + next_followup instantly

### Column: Emails
Email interaction count with **+1 Email** button.
- Displays: Current count
- Button: "+1 (5)" → click to increment
- Updates: Database, count, and `email_sent_date`

### Column: WhatsApp
WhatsApp message count with **+1 WA** button.
- Displays: Current count
- Button: "+1 (3)" → click to increment
- Updates: Database instantly

### Column: LinkedIn
LinkedIn message count with **+1 LinkedIn** button.
- Displays: Current count
- Button: "+1 (1)" → click to increment
- Updates: Database instantly

### Column: Status
Color badge showing lead status.
- Badge: "⚪ Default", "🟡 Meeting Booked", "🟢 Happy to Proceed", "🟢 Confirmed", "🔴 Not Available"
- Updates: Auto-changes based on row color

### Column: Actions
Two buttons: **✏️ Note** and **📅 Book**

**✏️ Note Button:**
- Opens modal dialog
- Type comment
- Click "Save Note"
- AJAX updates database
- Row color changes if comment triggers color logic
- Staff name + timestamp auto-added

**📅 Book Button:**
- Toggles `meeting_booked` between 0 and 1
- Label changes: "📅 Book" ↔ "❌ Booked"
- Row color changes to Yellow when booked
- Staff notification email sent automatically
- Button: AJAX no page refresh

### Column: Comments
Preview of comments (truncated to 40 chars).
- Full text: Visible on hover (tooltip)
- Editable: Via Note button
- Auto-logged: Timestamp added by system

---

## ⚡ AJAX Quick-Increment Feature

### How It Works

**1. Click Button:**
```
User clicks "+1 Call" button on lead row
```

**2. Button Loading State:**
```
Button.classList.add('loading')
Button becomes disabled (opacity 0.6)
```

**3. AJAX Request Sent:**
```javascript
POST /staff-dashboard.php
{
  action: 'increment_call',
  email: 'john@example.com',
  X-Requested-With: 'XMLHttpRequest'
}
```

**4. PHP Handler Processes:**
```php
// Get lead from email
$lead = $db->getLeadByEmail($email);

// Increment count
$update_data['call_attempt'] = $lead['call_attempt'] + 1;

// Recalculate next followup (Sunday bypass applies)
$update_data['next_followup'] = calculateNextFollowupDate();

// Update database
$db->updateLeadByEmail($email, $update_data);
```

**5. Response Returned:**
```json
{
  "status": "success",
  "action": "increment_call",
  "lead": { ...updated lead data... }
}
```

**6. UI Updates:**
```javascript
// Remove loading state
Button.classList.remove('loading')
Button.disabled = false

// Update button text with new count
Button.textContent = "+1 (3)"

// Show success notification
showNotification('✅ Lead updated successfully', 'success')
// Notification auto-hides after 3 seconds
```

**7. Page State:**
```
✓ NO page refresh
✓ Data persisted to database
✓ User feedback immediate
✓ Next follow-up recalculated
✓ Sunday bypass applied if applicable
```

### All AJAX Actions

| Button | Action | Updates | Recalculates |
|--------|--------|---------|--------------|
| +1 Call | `increment_call` | `call_attempt` | `next_followup` |
| +1 Email | `increment_email` | `email_count` + `email_sent_date` | `next_followup` |
| +1 WhatsApp | `increment_whatsapp` | `whatsapp_msg_count` | `next_followup` |
| +1 LinkedIn | `increment_linkedin` | `linkedin_msg` | `next_followup` |
| ✏️ Note | `update_comment` | `comments` | `next_followup` |
| 📅 Book | `toggle_meeting_booked` | `meeting_booked` + `status_color` | `next_followup` |

---

## 📝 Comment Modal Workflow

### Opening the Modal
```
1. Staff clicks "✏️ Note" button on lead row
2. Modal dialog appears (overlay background)
3. Textarea focused, ready for typing
```

### Composing Comment
```
- Type comment text
- No character limit (LONGTEXT in database)
- Markdown/formatting: Preserved as-is
```

### Saving Comment
```
1. Click "Save Note" button
2. Comment appended to existing comments
3. System adds timestamp: [YYYY-MM-DD HH:MM:SS]
4. Database updated via AJAX
5. Modal closes
6. Row color changes if comment triggers logic
7. Success notification appears
```

### Special Comment Logic
If comment contains certain keywords, it triggers automatic color changes:

**"Happy to Proceed":**
```
Comment: "Happy to Proceed with the partnership"
→ Row background turns Light Green
→ Status badge updates to "Happy to Proceed"
→ Automated "Happy to Proceed" email sent
```

**"Confirmed":**
```
Comment: "Deal Confirmed"
→ Row background turns Dark Green
→ Status badge updates to "Confirmed"
→ Confirmation email sent
→ email_automation_disabled set to 1
→ All future automated emails blocked
```

**"not available" / "not interested":**
```
Comment: "Lead not available until Q4"
→ Row background turns Red
→ Status badge updates to "Not Available"
→ email_automation_disabled set to 1
→ All future automated emails blocked
```

---

## 🔄 Sunday Bypass Feature

### Problem It Solves
"Don't schedule follow-ups on Sundays - people don't work on weekends"

### How It Works
Every time an interaction button is clicked:

```php
function calculateNextFollowupDate() {
    $tomorrow = new DateTime('tomorrow');
    
    // Check if tomorrow is Sunday (0 = Sunday in PHP)
    if ($tomorrow->format('w') == 0) {
        $tomorrow->modify('+1 day');  // Add 1 day → Monday
    }
    
    return $tomorrow->format('Y-m-d');  // Format: YYYY-MM-DD
}
```

### Example Scenarios

**Scenario 1: Click button on Friday**
```
Today: Friday May 22, 2026
Tomorrow: Saturday May 23, 2026
Is Saturday a Sunday? No
Next Follow-up: 2026-05-23
```

**Scenario 2: Click button on Saturday**
```
Today: Saturday May 23, 2026
Tomorrow: Sunday May 24, 2026
Is Sunday a Sunday? YES
Add 1 day: Monday May 25, 2026
Next Follow-up: 2026-05-25
```

**Scenario 3: Click button on Monday**
```
Today: Monday May 25, 2026
Tomorrow: Tuesday May 26, 2026
Is Tuesday a Sunday? No
Next Follow-up: 2026-05-26
```

---

## 📱 Responsive Design

### Desktop (1200px+)
- Full table displayed
- All columns visible
- No scrolling needed (if screen wide enough)
- 4 statistic cards in grid

### Tablet (768px - 1200px)
- Table horizontally scrollable
- Statistics grid: 2 columns
- Buttons stack slightly

### Mobile (< 768px)
- Table fully scrollable horizontally
- Statistics grid: 1 column
- Buttons stack vertically
- Font sizes reduced
- Padding reduced

---

## 🔔 Notification System

### Toast Notifications
Appear bottom-right corner, auto-dismiss in 3 seconds.

**Success Notification:**
```
✅ Lead updated successfully
(Green background, green border)
```

**Error Notification:**
```
❌ Network error
(Red background, red border)
```

**Auto-dismiss:**
```javascript
setTimeout(() => {
    notification.classList.add('hide');
    setTimeout(() => notification.remove(), 300);
}, 3000);  // 3 seconds
```

---

## 🔍 Pagination

If more than 50 leads:
```
← Previous | Page 1 | Next →
```

Click "Next" to fetch next 50 leads. Same sorting applied.

---

## ⌨️ Keyboard Shortcuts

**Esc Key:**
- Closes comment modal if open

**Tab Key:**
- Navigate between form fields in modal

---

## 🛡️ Security Features

✅ **CSRF Protection:** Available via `generateCSRFToken()` function  
✅ **SQL Injection Prevention:** Prepared statements (PDO)  
✅ **XSS Prevention:** HTML encoding with `htmlspecialchars()`  
✅ **Session Validation:** Checks `$_SESSION['role'] === 'staff'`  
✅ **AJAX Validation:** Checks `X-Requested-With` header  

---

## 🚀 Performance Optimization

- ⚡ **AJAX Interactions:** No page refresh
- 🔄 **Database Queries:** Indexed on email, assigned_to, lead_date
- 📦 **Pagination:** Limits to 50 leads per page
- 💾 **Caching:** Browser caches static assets
- 🗜️ **Compression:** .htaccess enables GZIP

---

## 📊 Database Queries Used

### Fetch Leads with Advanced Sorting
```sql
SELECT * FROM crm_leads
ORDER BY show_status ASC, color_priority ASC, lead_date DESC
LIMIT 50 OFFSET 0
```

### Get Statistics
```sql
SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN meeting_booked = 1 THEN 1 ELSE 0 END) as meeting_booked,
    SUM(CASE WHEN comments LIKE '%Happy to Proceed%' THEN 1 ELSE 0 END) as happy_to_proceed,
    SUM(CASE WHEN comments LIKE '%Confirmed%' THEN 1 ELSE 0 END) as confirmed
FROM crm_leads
```

### Increment Field
```sql
UPDATE crm_leads 
SET call_attempt = call_attempt + 1, next_followup = ? 
WHERE email = ?
```

---

## 🐛 Debugging Tips

### Check Browser Console
```javascript
F12 → Console tab
```
Look for JavaScript errors on button clicks.

### Check Server Logs
```bash
tail -f /var/log/php-errors.log
tail -f /path/to/crm/logs/crm.log
```

### Enable Development Mode
```php
// In config.php
define('APP_ENV', 'development');
```
Shows errors on page instead of logging.

### Test AJAX Manually
```bash
curl -X POST "https://b2bgrowthexpo.com/crm/staff-dashboard.php" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d "action=increment_call&email=test@example.com"
```

---

## 📞 Support

For issues or questions:
- 📧 Email: support@b2bgrowthexpo.com
- 🌐 Website: https://b2bgrowthexpo.com
- 📱 Check error logs first before contacting support

---

**Document Version:** 1.0  
**Last Updated:** May 22, 2026  
**Status:** Production Ready ✅
