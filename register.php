<?php
/**
 * Customer Registration Form
 * Create customer/user accounts and corresponding lead records
 */

session_start();

require_once 'config.php';
require_once 'db.php';

// Redirect logged in customers to their profile
if (isset($_SESSION['user_role']) && strcasecmp($_SESSION['user_role'], 'Customer') === 0) {
    redirect('customer-profile.php');
}

 $error_message = '';
 $success_message = '';
 $form_submitted = false;
 $form_data = [
     'first_name' => '',
     'last_name' => '',
     'email' => '',
     'interested_in' => [],
 ];

 if (isset($_SESSION['registration_success'])) {
     $success_message = $_SESSION['registration_success'];
     unset($_SESSION['registration_success']);
 }
 if (isset($_SESSION['registration_error'])) {
     $error_message = $_SESSION['registration_error'];
     unset($_SESSION['registration_error']);
 }
 if (isset($_SESSION['registration_data'])) {
     $form_data = $_SESSION['registration_data'];
     unset($_SESSION['registration_data']);
 }

// Handle registration
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
    $first_name = sanitize($_POST['first_name'] ?? '');
    $last_name = sanitize($_POST['last_name'] ?? '');
    $email = sanitize($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $password_confirm = $_POST['password_confirm'] ?? '';
    $interested_in = $_POST['interested_in'] ?? [];

    $form_submitted = true;

    if (!is_array($interested_in)) {
        $interested_in = [$interested_in];
    }

    // Validation
    if (empty($first_name) || empty($last_name) || empty($email) || empty($password) || empty($password_confirm) || empty($interested_in)) {
        $error_message = '❌ All fields are required, including first name, last name, email, password and at least one interest.';
    } elseif (!isValidEmail($email)) {
        $error_message = '❌ Please enter a valid email address.';
    } elseif (strlen($password) < 8) {
        $error_message = '❌ Password must be at least 8 characters long.';
    } elseif ($password !== $password_confirm) {
        $error_message = '❌ Passwords do not match.';
    } else {
        try {
            $pdo = null;
            // Only check email uniqueness during registration.
            $existing_email = $db->getUserByEmail($email);
            if ($existing_email) {
                $error_message = '❌ Email already registered.';
            } else {
                $interests_csv = implode(', ', array_map('sanitize', $interested_in));
                $password_hash = password_hash($password, PASSWORD_BCRYPT);

                $pdo = $db->getConnection();
                $pdo->beginTransaction();

                // Build crm_users insert dynamically based on actual columns
                $userCols = $db->getTableColumns('crm_users');
                $insertCols = [];
                $insertParams = [];
                if (in_array('email', $userCols, true)) {
                    $insertCols[] = 'email';
                    $insertParams[] = $email;
                }
                if (in_array('password_hash', $userCols, true)) {
                    $insertCols[] = 'password_hash';
                    $insertParams[] = $password_hash;
                }
                if (in_array('role', $userCols, true)) {
                    $insertCols[] = 'role';
                    $insertParams[] = 'Customer';
                }
                if (in_array('is_active', $userCols, true)) {
                    $insertCols[] = 'is_active';
                    $insertParams[] = 1;
                }

                if (empty($insertCols)) {
                    // Fallback minimal insert
                    $query_user = "INSERT INTO crm_users (email, password_hash, role) VALUES (?, ?, 'Customer')";
                    $stmt_user = $db->execute($query_user, [$email, $password_hash]);
                } else {
                    $placeholders = implode(', ', array_fill(0, count($insertCols), '?'));
                    $query_user = 'INSERT INTO crm_users (' . implode(', ', $insertCols) . ') VALUES (' . $placeholders . ')';
                    $stmt_user = $db->execute($query_user, $insertParams);
                }
+                $created_user_id = $stmt_user ? $db->getConnection()->lastInsertId() : null;

                if (!$stmt_user) {
                    $pdo->rollBack();
                    $dbErr = $db->getLastError();
                    $error_message = '❌ Failed to create user account. ' . ($dbErr ? 'DB: ' . $dbErr : 'Please try again.');
                    error_log('Registration error: ' . $dbErr);
                } else {
                    // Build lead insert dynamically and include first_name, last_name when available
                    $leadCols = $db->getTableColumns('crm_leads');
                    $leadInsertCols = [];
                    $leadParams = [];
                    if (in_array('email', $leadCols, true)) {
                        $leadInsertCols[] = 'email';
                        $leadParams[] = $email;
                    }
                    if (in_array('first_name', $leadCols, true)) {
                        $leadInsertCols[] = 'first_name';
                        $leadParams[] = $first_name;
                    }
                    if (in_array('last_name', $leadCols, true)) {
                        $leadInsertCols[] = 'last_name';
                        $leadParams[] = $last_name;
                    }
                    if (in_array('lead_date', $leadCols, true)) {
                        $leadInsertCols[] = 'lead_date';
                        $leadParams[] = date('Y-m-d H:i:s');
                    }
                    if (in_array('interested_in', $leadCols, true)) {
                        $leadInsertCols[] = 'interested_in';
                        $leadParams[] = $interests_csv;
                    }

                    if (empty($leadInsertCols)) {
                        $query_lead = "INSERT INTO crm_leads (email, lead_date, interested_in) VALUES (?, NOW(), ?)";
                        $stmt_lead = $db->execute($query_lead, [$email, $interests_csv]);
                    } else {
                        $placeholders = implode(', ', array_fill(0, count($leadInsertCols), '?'));
                        $query_lead = 'INSERT INTO crm_leads (' . implode(', ', $leadInsertCols) . ') VALUES (' . $placeholders . ')';
                        $stmt_lead = $db->execute($query_lead, $leadParams);
                    }

                    if (!$stmt_lead) {
                        $pdo->rollBack();
                        $dbErr = $db->getLastError();
                        $error_message = '❌ Failed to create lead profile. ' . ($dbErr ? 'DB: ' . $dbErr : 'Please try again.');
                        error_log('Lead creation error: ' . $dbErr);
                    } else {
                        $pdo->commit();
                        if ($created_user_id) {
                            $_SESSION['user_id'] = $created_user_id;
                        }
                        $_SESSION['email'] = $email;
                        $_SESSION['role'] = 'Customer';
                        $_SESSION['user_role'] = 'Customer';
                        header('Location: customer-profile.php');
                        exit;
                    }
                }
            }
        } catch (Exception $e) {
            if ($pdo && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_message = '❌ An error occurred: ' . $e->getMessage();
        }
    }

    if (!empty($error_message)) {
        $_SESSION['registration_error'] = $error_message;
        $_SESSION['registration_data'] = [
            'first_name' => $first_name,
            'last_name' => $last_name,
            'email' => $email,
            'interested_in' => $interested_in,
        ];
        header('Location: register.php');
        exit;
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Registration - B2B Growth Expo CRM</title>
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
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .register-container {
            width: 100%;
            max-width: 450px;
            background: white;
            border-radius: 12px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
            overflow: hidden;
        }

        .register-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 40px 30px;
            text-align: center;
        }

        .register-header h1 {
            font-size: 28px;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .register-header p {
            font-size: 14px;
            opacity: 0.9;
        }

        .register-body {
            padding: 40px 30px;
        }

        .error-message {
            background: #fee;
            color: #c33;
            padding: 12px 14px;
            border-radius: 6px;
            margin-bottom: 20px;
            border-left: 4px solid #c33;
            font-size: 13px;
        }

        .success-message {
            background: #efe;
            color: #3c3;
            padding: 12px 14px;
            border-radius: 6px;
            margin-bottom: 20px;
            border-left: 4px solid #3c3;
            font-size: 13px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
            color: #333;
            font-size: 14px;
        }

        .form-group input {
            width: 100%;
            padding: 12px 14px;
            border: 1px solid #ddd;
            border-radius: 6px;
            font-size: 14px;
            transition: border-color 0.3s ease;
        }

        .form-group input:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }

        .password-requirements {
            background: #f8f9fa;
            padding: 12px 14px;
            border-radius: 6px;
            font-size: 12px;
            color: #666;
            margin-top: 10px;
            line-height: 1.6;
        }

        .password-requirements ul {
            margin-left: 20px;
            margin-top: 8px;
        }

        .password-requirements li {
            margin-bottom: 4px;
        }

        .submit-btn {
            width: 100%;
            padding: 12px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
            margin-top: 10px;
        }

        .submit-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.3);
        }

        .submit-btn:active {
            transform: translateY(0);
        }

        .divider {
            text-align: center;
            margin: 20px 0;
            font-size: 12px;
            color: #999;
        }

        .footer-text {
            text-align: center;
            margin-top: 20px;
            font-size: 12px;
            color: #666;
        }

        .footer-text a {
            color: #667eea;
            text-decoration: none;
            font-weight: 600;
        }

        .footer-text a:hover {
            text-decoration: underline;
        }

        .form-info {
            background: #f0f7ff;
            border: 1px solid #b3d9ff;
            padding: 12px 14px;
            border-radius: 6px;
            font-size: 13px;
            color: #0a4a99;
            margin-bottom: 20px;
            line-height: 1.5;
        }

        .multi-select {
            position: relative;
        }

        .multi-select-trigger {
            width: 100%;
            text-align: left;
            padding: 12px 14px;
            border: 1px solid #ddd;
            border-radius: 6px;
            background: #fff;
            cursor: pointer;
            font-size: 14px;
            color: #333;
        }

        .multi-select-options {
            position: absolute;
            width: 100%;
            top: calc(100% + 6px);
            left: 0;
            background: #fff;
            border: 1px solid #ddd;
            border-radius: 8px;
            box-shadow: 0 18px 45px rgba(0, 0, 0, 0.12);
            max-height: 220px;
            overflow-y: auto;
            z-index: 10;
            display: none;
        }

        .multi-select-options.open {
            display: block;
        }

        .multi-select-option {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 11px 14px;
            cursor: pointer;
            transition: background 0.2s ease;
        }

        .multi-select-option:hover,
        .multi-select-option.selected {
            background: #f4f6ff;
        }

        .multi-select-option .checkbox {
            width: 18px;
            text-align: center;
            color: #4f46e5;
            font-weight: 700;
        }

        .selected-items {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
        }

        .selected-item {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            border-radius: 9999px;
            background: #eef2ff;
            color: #1f2937;
            font-size: 13px;
        }

        .selected-item .remove-item {
            border: none;
            background: none;
            color: #4b5563;
            font-size: 14px;
            cursor: pointer;
            line-height: 1;
            padding: 0;
        }

        @media (max-width: 480px) {
            .register-container {
                border-radius: 0;
            }

            .register-header {
                padding: 30px 20px;
            }

            .register-header h1 {
                font-size: 22px;
            }

            .register-body {
                padding: 30px 20px;
            }
        }
    </style>
</head>
<body>
    <div class="register-container">
        <div class="register-header">
            <h1>👤 Customer Registration</h1>
            <p>Create your user account for the B2B Growth Expo customer portal</p>
        </div>

        <div class="register-body">
            <?php if (!empty($error_message)): ?>
                <div class="error-message"><?php echo $error_message; ?></div>
            <?php endif; ?>

            <?php if (!empty($success_message)): ?>
                <div class="success-message"><?php echo $success_message; ?></div>
            <?php endif; ?>

            <?php if (!$success_message): ?>
                    <form method="POST" action="">
                    <div class="form-row">
                        <div class="form-group">
                            <label for="first_name">First Name</label>
                            <input type="text" id="first_name" name="first_name" 
                                   placeholder="Enter your first name"
                                   value="<?php echo htmlspecialchars($form_data['first_name'] ?? '', ENT_QUOTES); ?>"
                                   required>
                        </div>
                        <div class="form-group">
                            <label for="last_name">Last Name</label>
                            <input type="text" id="last_name" name="last_name" 
                                   placeholder="Enter your last name"
                                   value="<?php echo htmlspecialchars($form_data['last_name'] ?? '', ENT_QUOTES); ?>"
                                   required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input type="email" id="email" name="email" 
                               placeholder="you@example.com"
                               value="<?php echo htmlspecialchars($form_data['email'] ?? '', ENT_QUOTES); ?>"
                               required>
                    </div>

                    <div class="form-group">
                        <label for="password">Password</label>
                        <input type="password" id="password" name="password" 
                               placeholder="Create a strong password"
                               required>
                        <div class="password-requirements">
                            <strong>Requirements:</strong>
                            <ul>
                                <li>At least 8 characters long</li>
                                <li>Mix of letters and numbers recommended</li>
                                <li>Use special characters for extra security</li>
                            </ul>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="password_confirm">Confirm Password</label>
                        <input type="password" id="password_confirm" name="password_confirm" 
                               placeholder="Re-enter your password"
                               required>
                        <div id="password_match_msg" style="margin-top:8px;font-size:13px;"></div>
                    </div>

                    <div class="form-group">
                        <label for="interested_in_input">Interested In</label>
                        <div class="multi-select" id="interested_in_control">
                            <button type="button" class="multi-select-trigger" id="interested_in_trigger" aria-haspopup="true" aria-expanded="false">
                                Select interests...
                            </button>
                            <div class="multi-select-options" id="interested_in_options" aria-hidden="true">
                                <?php
                                $options = ['Exhibitor', 'Speaker', 'Partner', 'Member'];
                                $selected = $form_data['interested_in'] ?? [];
                                if (!is_array($selected)) {
                                    $selected = [$selected];
                                }
                                foreach ($options as $option): ?>
                                    <div class="multi-select-option <?php echo in_array($option, $selected) ? 'selected' : ''; ?>" data-value="<?php echo $option; ?>">
                                        <span class="checkbox"><?php echo in_array($option, $selected) ? '✓' : ''; ?></span>
                                        <span class="option-label"><?php echo $option; ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div id="selected_interests" class="selected-items">
                            <?php foreach ($selected as $option): ?>
                                <span class="selected-item">
                                    <?php echo $option; ?>
                                    <button type="button" class="remove-item" data-value="<?php echo $option; ?>">×</button>
                                </span>
                            <?php endforeach; ?>
                        </div>
                        <div id="selected_interest_inputs">
                            <?php foreach ($selected as $option): ?>
                                <input type="hidden" name="interested_in[]" value="<?php echo htmlspecialchars($option, ENT_QUOTES); ?>">
                            <?php endforeach; ?>
                        </div>
                        <small style="display:block;margin-top:8px;color:#666;">Click the box to open the interest list, then select one or more options.</small>
                    </div>

                    <button type="submit" name="register" value="1" class="submit-btn">
                        Create Account
                    </button>
                </form>
            <?php endif; ?>

            <div class="divider">OR</div>

            <div class="footer-text">
                Already have an account? <a href="index.php">Sign in here</a>
                <br><br>
                <span style="color: #999;">For support: support@b2bgrowthhub.com</span>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const trigger = document.getElementById('interested_in_trigger');
            const optionsPanel = document.getElementById('interested_in_options');
            const options = Array.from(document.querySelectorAll('.multi-select-option'));
            const selectedContainer = document.getElementById('selected_interests');
            const inputsContainer = document.getElementById('selected_interest_inputs');
            const control = document.getElementById('interested_in_control');

            function updateTrigger() {
                const selectedValues = options.filter(option => option.classList.contains('selected')).map(option => option.dataset.value);
                trigger.textContent = selectedValues.length ? selectedValues.join(', ') : 'Select interests...';
                trigger.setAttribute('aria-expanded', selectedValues.length ? 'true' : 'false');
            }

            function renderSelection() {
                selectedContainer.innerHTML = '';
                inputsContainer.innerHTML = '';

                options.forEach(option => {
                    if (option.classList.contains('selected')) {
                        const value = option.dataset.value;

                        const badge = document.createElement('span');
                        badge.className = 'selected-item';
                        badge.innerHTML = value;

                        const removeBtn = document.createElement('button');
                        removeBtn.type = 'button';
                        removeBtn.className = 'remove-item';
                        removeBtn.dataset.value = value;
                        removeBtn.textContent = '×';
                        badge.appendChild(removeBtn);
                        selectedContainer.appendChild(badge);

                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'interested_in[]';
                        input.value = value;
                        inputsContainer.appendChild(input);
                    }
                });

                updateTrigger();
            }

            function toggleOption(option) {
                option.classList.toggle('selected');
                const checkmark = option.querySelector('.checkbox');
                checkmark.textContent = option.classList.contains('selected') ? '✓' : '';
                renderSelection();
            }

            trigger.addEventListener('click', function () {
                const isOpen = optionsPanel.classList.toggle('open');
                optionsPanel.setAttribute('aria-hidden', !isOpen);
                trigger.setAttribute('aria-expanded', isOpen.toString());
            });

            options.forEach(option => {
                option.addEventListener('click', function () {
                    toggleOption(this);
                });
            });

            selectedContainer.addEventListener('click', function (event) {
                const removeBtn = event.target.closest('.remove-item');
                if (!removeBtn) return;
                const value = removeBtn.dataset.value;
                const option = options.find(option => option.dataset.value === value);
                if (option) toggleOption(option);
            });

            document.addEventListener('click', function (event) {
                if (!control.contains(event.target)) {
                    optionsPanel.classList.remove('open');
                    optionsPanel.setAttribute('aria-hidden', 'true');
                    trigger.setAttribute('aria-expanded', 'false');
                }
            });

            renderSelection();
        });
    </script>
    <script>
        // Password match feedback
        document.addEventListener('DOMContentLoaded', function () {
            const pwd = document.getElementById('password');
            const pwdConfirm = document.getElementById('password_confirm');
            const msg = document.getElementById('password_match_msg');

            function checkMatch() {
                if (!pwd || !pwdConfirm || !msg) return;
                const a = pwd.value || '';
                const b = pwdConfirm.value || '';
                if (!b) {
                    msg.textContent = '';
                    return;
                }
                if (a === b) {
                    msg.textContent = '✅ Passwords match';
                    msg.style.color = '#0a4a99';
                } else {
                    msg.textContent = '❌ Passwords do not match';
                    msg.style.color = '#c33';
                }
            }

            if (pwdConfirm) pwdConfirm.addEventListener('input', checkMatch);
            if (pwd) pwd.addEventListener('input', checkMatch);
        });
    </script>
</body>
</html>
