<?php
// Start output buffering and set headers FIRST
ob_start();
error_reporting(0);
ini_set('display_errors', 0);
header('Content-Type: application/json');

// Include email function
require_once __DIR__ . '/send-email.php';

// Simple JSON response function
function json_response($success, $message = '', $data = []) {
    $response = ['success' => $success];
    if ($message) $response['message'] = $message;
    if (!empty($data)) $response = array_merge($response, $data);

    // Clear any previous output and send JSON
    while (ob_get_level() > 0) ob_end_clean();
    echo json_encode($response);
    exit;
}

session_start();

// Get input data
$input = file_get_contents('php://input');
if (empty($input)) {
    json_response(false, 'No data received');
}

$data = json_decode($input, true);
if (json_last_error() !== JSON_ERROR_NONE || !$data) {
    json_response(false, 'Invalid JSON data received');
}

// Log received data for debugging
error_log("Received enrollment data: " . print_r($data, true));

// Simple database connection
try {
    $pdo = new PDO("mysql:host=localhost;dbname=novatech_db", "root", "");
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    json_response(false, 'Database connection failed');
}

// Base login URL — UPDATE THIS TO YOUR REAL DOMAIN
$login_url = "https://novatechfet.co.za/login.php"; // Removed trailing space

try {
    $pdo->beginTransaction();

    $action = $data['action'] ?? 'register';
    $email = $data['email'] ?? '';
    $package = $data['package_selected'] ?? 'Basic';
    $subjects = json_decode($data['subjects'] ?? '[]', true) ?: [];

    if ($action === 'upgrade') {
        // Upgrade logic
        if (!isset($_SESSION['user_id']) || $_SESSION['user_id'] != ($data['user_id'] ?? 0)) {
            json_response(false, 'User authentication failed');
        }

        $studentId = $data['user_id'];
        $newPackage = $data['new_package'];

        // Verify user exists
        $stmt = $pdo->prepare("SELECT id, email, first_name, surname, matric_exam_number FROM students WHERE id = ?");
        $stmt->execute([$studentId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            json_response(false, 'User not found');
        }

        // Update package
        $stmt = $pdo->prepare("UPDATE students SET package_selected = ?, subjects = ? WHERE id = ?");
        $stmt->execute([$newPackage, json_encode($subjects), $studentId]);

        // Update enrollments - DELETE FIRST
        $stmt = $pdo->prepare("DELETE FROM enrollments WHERE user_id = ?");
        $stmt->execute([$studentId]);

        // Insert new enrollments
        foreach ($subjects as $subject) {
            $stmt = $pdo->prepare("SELECT id FROM courses WHERE course_name = ?");
            $stmt->execute([$subject]);
            $course = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($course) {
                $stmt = $pdo->prepare("INSERT INTO enrollments (user_id, course_id, course_name, progress, lessons_remaining) VALUES (?, ?, ?, 0, 0)");
                $stmt->execute([$studentId, $course['id'], $subject]);
            } else {
                error_log("Course not found for subject: $subject");
                $stmt = $pdo->prepare("INSERT INTO enrollments (user_id, course_id, course_name, progress, lessons_remaining) VALUES (?, NULL, ?, 0, 0)");
                $stmt->execute([$studentId, $subject]);
            }
        }

        // Log payment
        $amounts = ['Basic' => 0, 'Standard' => 699, 'Premium' => 1199];
        $amount = $amounts[$newPackage] ?? 0;
        $stmt = $pdo->prepare("INSERT INTO payments (student_id, package, amount, status) VALUES (?, ?, ?, 'Completed')");
        $stmt->execute([$studentId, $newPackage, $amount]);

        $pdo->commit();

        // 📧 Send upgrade success email to student
        $fullName = trim($user['first_name'] . ' ' . $user['surname']);
        $welcome_subject = "Your Package Has Been Upgraded!";
        $welcome_body = generateStudentEmailTemplate($fullName, $user['email'], '', $newPackage, $subjects, $login_url, 'upgrade');
        sendEmail($user['email'], $welcome_subject, $welcome_body);

        // 📧 Send billing email if not Basic
        if ($newPackage !== 'Basic') {
            $billing_subject = "NovaTech - Subscription Confirmation for {$newPackage} Package";
            $billing_body = generateBillingEmailTemplate(
                $fullName,
                $user['email'],
                $newPackage,
                $amount,
                $user['email']
            );
            sendEmail($user['email'], $billing_subject, $billing_body);
        }

        json_response(true, 'Package upgraded successfully', ['student_id' => $studentId]);

    } elseif ($action === 'renew') {
        // Renewal logic
        if (!isset($_SESSION['user_id']) || $_SESSION['user_id'] != ($data['user_id'] ?? 0)) {
            json_response(false, 'User authentication failed');
        }

        $studentId = $data['user_id'];
        $package = $data['new_package'];

        // Update subscription dates
        $stmt = $pdo->prepare("UPDATE students SET subscription_start_date = ?, subscription_end_date = ? WHERE id = ?");
        $stmt->execute([date('Y-m-d'), date('Y-m-d', strtotime('+30 days')), $studentId]);

        // Log payment
        $amounts = ['Basic' => 0, 'Standard' => 699, 'Premium' => 1199];
        $amount = $amounts[$package] ?? 0;
        $stmt = $pdo->prepare("INSERT INTO payments (student_id, package, amount, status) VALUES (?, ?, ?, 'Completed')");
        $stmt->execute([$studentId, $package, $amount]);

        $pdo->commit();

        // Fetch user for email
        $stmt = $pdo->prepare("SELECT email, first_name, surname, matric_exam_number FROM students WHERE id = ?");
        $stmt->execute([$studentId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        // 📧 Send renewal email to student
        $fullName = trim($user['first_name'] . ' ' . $user['surname']);
        $welcome_subject = "Your Package Has Been Renewed!";
        $welcome_body = generateStudentEmailTemplate($fullName, $user['email'], '', $package, $subjects, $login_url, 'renew');
        sendEmail($user['email'], $welcome_subject, $welcome_body);

        // 📧 Send billing email if not Basic
        if ($package !== 'Basic') {
            $billing_subject = "NovaTech - Subscription Confirmation for {$package} Package";
            $billing_body = generateBillingEmailTemplate(
                $fullName,
                $user['email'],
                $package,
                $amount,
                $user['email']
            );
            sendEmail($user['email'], $billing_subject, $billing_body);
        }

        json_response(true, 'Package renewed successfully', ['student_id' => $studentId]);

    } else {
        // NEW ENROLLMENT
        if (empty($email)) {
            json_response(false, 'Email is required');
        }

        // Check if email exists
        $stmt = $pdo->prepare("SELECT id FROM students WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            json_response(false, 'Email already exists');
        }

        // Check matric number
        $matricNumber = $data['matric_exam_number'] ?? '';
        if (!empty($matricNumber)) {
            $stmt = $pdo->prepare("SELECT id FROM students WHERE matric_exam_number = ?");
            $stmt->execute([$matricNumber]);
            if ($stmt->fetch()) {
                json_response(false, 'Matric number already registered');
            }
        }

        // Generate password
        $rawPassword = $data['password'] ?? bin2hex(random_bytes(8));
        $hashedPassword = password_hash($rawPassword, PASSWORD_DEFAULT);

        // Prepare the SQL statement for inserting into students
        $fields = [
            'email', 'phone', 'password', 'first_name', 'surname', 'dob', 'gender', 'id_passport',
            'street', 'city', 'province', 'postal_code', 'nationality', 'emergency_contact_name', 'emergency_contact_phone',
            'subjects', 'matric_exam_number', 'financier_type', 'package_selected', 'payment_method',
            'subscription_start_date', 'subscription_end_date', 'enrollment_confirmed'
        ];

        $financierType = $data['financier_type'] ?? '';
        if ($financierType === 'Parent/Guardian') {
            $fields[] = 'financier_name';
            $fields[] = 'financier_relationship';
            $fields[] = 'financier_id_passport';
            $fields[] = 'financier_phone';
            $fields[] = 'financier_email';
            $fields[] = 'financier_address';
        }

        $fieldList = implode(', ', $fields);
        $placeholders = str_repeat('?, ', count($fields) - 1) . '?';
        $sql = "INSERT INTO students ($fieldList) VALUES ($placeholders)";

        $stmt = $pdo->prepare($sql);

        $values = [
            $email,
            $data['phone'] ?? '',
            $hashedPassword,
            $data['first_name'] ?? '',
            $data['surname'] ?? '',
            $data['dob'] ?? null,
            $data['gender'] ?? '',
            $data['id_passport'] ?? '',
            $data['street'] ?? '',
            $data['city'] ?? '',
            $data['province'] ?? '',
            $data['postal_code'] ?? '',
            $data['nationality'] ?? '',
            $data['emergency_contact_name'] ?? '',
            $data['emergency_contact_phone'] ?? '',
            json_encode($subjects),
            $matricNumber,
            $financierType,
            $package,
            $data['payment_method'] ?? 'Credit Card',
            date('Y-m-d'),
            date('Y-m-d', strtotime('+30 days')),
            1
        ];

        if ($financierType === 'Parent/Guardian') {
            $values[] = $data['financier_name'] ?? '';
            $values[] = $data['financier_relationship'] ?? '';
            $values[] = $data['financier_id_passport'] ?? '';
            $values[] = $data['financier_phone'] ?? '';
            $values[] = $data['financier_email'] ?? '';
            $values[] = $data['financier_address'] ?? '';
        }

        $result = $stmt->execute($values);

        if (!$result) {
            json_response(false, 'Failed to create student record');
        }

        $studentId = $pdo->lastInsertId();

        // Create enrollments
        foreach ($subjects as $subject) {
            $stmt = $pdo->prepare("SELECT id FROM courses WHERE course_name = ?");
            $stmt->execute([$subject]);
            $course = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($course) {
                $stmt = $pdo->prepare("INSERT INTO enrollments (user_id, course_id, course_name, progress, lessons_remaining) VALUES (?, ?, ?, 0, 0)");
                $stmt->execute([$studentId, $course['id'], $subject]);
            } else {
                error_log("Course not found for subject: $subject");
                $stmt = $pdo->prepare("INSERT INTO enrollments (user_id, course_id, course_name, progress, lessons_remaining) VALUES (?, NULL, ?, 0, 0)");
                $stmt->execute([$studentId, $subject]);
            }
        }

        // Handle Parent/Guardian financier
        if (($data['financier_type'] ?? '') === 'Parent/Guardian' && !empty($data['financier_email'] ?? '')) {
            $parentPassword = bin2hex(random_bytes(6));
            $hashedParentPassword = password_hash($parentPassword, PASSWORD_DEFAULT);

            $stmt = $pdo->prepare("INSERT INTO financiers (student_id, email, password, role) VALUES (?, ?, ?, 'Parent')");
            $stmt->execute([$studentId, $data['financier_email'], $hashedParentPassword]);

            // 📧 Send parent email — USERNAME = STUDENT'S MATRIC NUMBER
            $parentName = $data['financier_name'] ?? 'Parent/Guardian';
            $parent_subject = "Your Child's Enrollment at NovaTech FET College";
            $parent_body = generateParentEmailTemplate($parentName, $matricNumber, $parentPassword, $login_url);
            sendEmail($data['financier_email'], $parent_subject, $parent_body);
        }

        // Log payment
        $amounts = ['Basic' => 0, 'Standard' => 699, 'Premium' => 1199];
        $amount = $amounts[$package] ?? 0;
        $stmt = $pdo->prepare("INSERT INTO payments (student_id, package, amount, status) VALUES (?, ?, ?, 'Completed')");
        $stmt->execute([$studentId, $package, $amount]);

        $pdo->commit();

        // 📧 Send student welcome email
        $fullName = trim(($data['first_name'] ?? '') . ' ' . ($data['surname'] ?? ''));
        $welcome_subject = "Welcome to NovaTech FET College!";
        $welcome_body = generateStudentEmailTemplate($fullName, $email, $rawPassword, $package, $subjects, $login_url, 'register');
        sendEmail($email, $welcome_subject, $welcome_body);

        // 📧 Send billing email if not Basic
        if ($package !== 'Basic') {
            $payerEmail = $email;
            $payerName = $fullName;

            if (($data['financier_type'] ?? '') === 'Parent/Guardian' && !empty($data['financier_email'] ?? '')) {
                $payerEmail = $data['financier_email'];
                $payerName = $data['financier_name'] ?? 'Parent/Guardian';
            }

            $billing_subject = "NovaTech - Subscription Confirmation for {$package} Package";
            $billing_body = generateBillingEmailTemplate(
                $payerName,
                $payerEmail,
                $package,
                $amount,
                $email
            );
            sendEmail($payerEmail, $billing_subject, $billing_body);
        }

        json_response(true, 'Enrollment successful', ['student_id' => $studentId]);
    }

} catch (Exception $e) {
    $pdo->rollBack();
    error_log("Enrollment error: " . $e->getMessage());
    json_response(false, 'System error occurred. Please try again.');
}

// =============== EMAIL TEMPLATES ===============
// All templates now use the same consistent layout

function generateStudentEmailTemplate($fullName, $email, $password, $package, $subjects, $login_url, $type = 'register') {
    $actionText = match($type) {
        'upgrade' => 'upgraded',
        'renew' => 'renewed',
        default => 'completed'
    };

    $passwordSection = $password ? "<div class=\"login-detail\">
                    <span class=\"login-label\">Password:</span>
                    <span class=\"login-value\"><span class=\"password-highlight\">{$password}</span></span>
                </div>" : '';

    return "
<!DOCTYPE html>
<html lang=\"en\">
<head>
    <meta charset=\"UTF-8\">
    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">
    <title>Welcome to NovaTech</title>
    <style>
        body { font-family: 'Poppins', Arial, sans-serif; background-color: #f9f9f9; margin: 0; padding: 20px; color: #333; }
        .container { max-width: 600px; margin: 0 auto; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 20px rgba(0,0,0,0.05); }
        .header { background: linear-gradient(135deg, #1e3a8a, #2d5aa8); color: white; text-align: center; padding: 30px 20px; }
        .header h1 { font-size: 28px; margin: 0; font-weight: 700; }
        .header p { font-size: 16px; opacity: 0.9; margin: 10px 0 0; }
        .content { padding: 30px; line-height: 1.6; }
        .greeting { font-size: 18px; margin-bottom: 20px; }
        .login-box { background: #faf8eb; border-left: 4px solid #1e3a8a; border-radius: 10px; padding: 20px; margin: 25px 0; }
        .login-box h3 { color: #1e3a8a; margin-top: 0; font-size: 22px; font-weight: 600; }
        .login-detail { display: flex; align-items: center; margin: 15px 0; }
        .login-label { font-weight: bold; width: 100px; display: block; }
        .login-value { flex: 1; }
        .login-value a { color: #1e3a8a; text-decoration: underline; }
        .password-highlight { background: #1e3a8a; color: #facc15; padding: 8px 15px; border-radius: 6px; font-weight: bold; font-size: 16px; display: inline-block; }
        .note { font-style: italic; margin: 15px 0; color: #555; }
        .cta-button { display: block; width: 100%; max-width: 250px; background: #facc15; color: #1e3a8a; text-decoration: none; text-align: center; padding: 15px 20px; border-radius: 8px; font-weight: bold; font-size: 18px; margin: 25px auto; box-shadow: 0 4px 10px rgba(250, 204, 21, 0.3); transition: transform 0.2s, box-shadow 0.2s; }
        .cta-button:hover { transform: translateY(-2px); box-shadow: 0 6px 15px rgba(250, 204, 21, 0.4); }
        .footer { background: #1e3a8a; color: white; text-align: center; padding: 20px; font-size: 14px; }
        .footer p { margin: 5px 0; }
    </style>
</head>
<body>
    <div class=\"container\">
        <div class=\"header\">
            <h1>Congratulations! You're Enrolled at NovaTech!</h1>
            <p>Your journey to academic success starts now!</p>
        </div>
        <div class=\"content\">
            <p class=\"greeting\">Hello {$fullName},</p>
            <p>We're thrilled to welcome you to the NovaTech family! Your enrollment for the <strong>{$package} Package</strong> has been {$actionText}.</p>

            <div class=\"login-box\">
                <h3>Your Login Details</h3>
                <div class=\"login-detail\">
                    <span class=\"login-label\">Username:</span>
                    <span class=\"login-value\"><a href=\"mailto:{$email}\">{$email}</a></span>
                </div>
                {$passwordSection}
                <p class=\"note\">Please keep this information safe.</p>
            </div>

            <p>You can now log in to your personal dashboard to access your courses and track your progress.</p>

            <a href=\"{$login_url}\" class=\"cta-button\">Go to Dashboard</a>
        </div>
        <div class=\"footer\">
            <p>NovaTech Enrollment System</p>
            <p>Empowering students to achieve their academic dreams</p>
        </div>
    </div>
</body>
</html>
";
}

function generateParentEmailTemplate($parentName, $matricNumber, $password, $login_url) {
    return "
<!DOCTYPE html>
<html lang=\"en\">
<head>
    <meta charset=\"UTF-8\">
    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">
    <title>Your Child's Enrollment</title>
    <style>
        body { font-family: 'Poppins', Arial, sans-serif; background-color: #f9f9f9; margin: 0; padding: 20px; color: #333; }
        .container { max-width: 600px; margin: 0 auto; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 20px rgba(0,0,0,0.05); }
        .header { background: linear-gradient(135deg, #1e3a8a, #2d5aa8); color: white; text-align: center; padding: 30px 20px; }
        .header h1 { font-size: 28px; margin: 0; font-weight: 700; }
        .header p { font-size: 16px; opacity: 0.9; margin: 10px 0 0; }
        .content { padding: 30px; line-height: 1.6; }
        .greeting { font-size: 18px; margin-bottom: 20px; }
        .login-box { background: #faf8eb; border-left: 4px solid #1e3a8a; border-radius: 10px; padding: 20px; margin: 25px 0; }
        .login-box h3 { color: #1e3a8a; margin-top: 0; font-size: 22px; font-weight: 600; }
        .login-detail { display: flex; align-items: center; margin: 15px 0; }
        .login-label { font-weight: bold; width: 100px; display: block; }
        .login-value { flex: 1; }
        .password-highlight { background: #1e3a8a; color: #facc15; padding: 8px 15px; border-radius: 6px; font-weight: bold; font-size: 16px; display: inline-block; }
        .note { font-style: italic; margin: 15px 0; color: #555; }
        .cta-button { display: block; width: 100%; max-width: 250px; background: #facc15; color: #1e3a8a; text-decoration: none; text-align: center; padding: 15px 20px; border-radius: 8px; font-weight: bold; font-size: 18px; margin: 25px auto; box-shadow: 0 4px 10px rgba(250, 204, 21, 0.3); transition: transform 0.2s, box-shadow 0.2s; }
        .cta-button:hover { transform: translateY(-2px); box-shadow: 0 6px 15px rgba(250, 204, 21, 0.4); }
        .footer { background: #1e3a8a; color: white; text-align: center; padding: 20px; font-size: 14px; }
        .footer p { margin: 5px 0; }
    </style>
</head>
<body>
    <div class=\"container\">
        <div class=\"header\">
            <h1>Welcome, Parent/Guardian!</h1>
            <p>Your child has been successfully enrolled.</p>
        </div>
        <div class=\"content\">
            <p class=\"greeting\">Dear {$parentName},</p>
            <p>We're excited to have your child join the NovaTech family! As a parent/guardian, you now have access to monitor their progress.</p>

            <div class=\"login-box\">
                <h3>Your Parent Dashboard Login</h3>
                <div class=\"login-detail\">
                    <span class=\"login-label\">Username:</span>
                    <span class=\"login-value\"><strong>{$matricNumber}</strong></span>
                </div>
                <div class=\"login-detail\">
                    <span class=\"login-label\">Password:</span>
                    <span class=\"login-value\"><span class=\"password-highlight\">{$password}</span></span>
                </div>
                <p class=\"note\">Please keep this information safe.</p>
            </div>

            <p>You can now log in to your parent dashboard to view your child’s course progress and communicate with teachers.</p>

            <a href=\"{$login_url}\" class=\"cta-button\">Go to Parent Dashboard</a>
        </div>
        <div class=\"footer\">
            <p>NovaTech Enrollment System</p>
            <p>Empowering students to achieve their academic dreams</p>
        </div>
    </div>
</body>
</html>
";
}

function generateBillingEmailTemplate($payerName, $payerEmail, $package, $amount, $studentEmail) {
    $amountFormatted = number_format($amount, 2, '.', ',');
    $billingCycle = "Monthly subscription";
    $supportEmail = "rumbidzochatsauka@gmail.com";

    return "
<!DOCTYPE html>
<html lang=\"en\">
<head>
    <meta charset=\"UTF-8\">
    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">
    <title>Subscription Confirmation</title>
    <style>
        body { font-family: 'Poppins', Arial, sans-serif; background-color: #f9f9f9; margin: 0; padding: 20px; color: #333; }
        .container { max-width: 600px; margin: 0 auto; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 20px rgba(0,0,0,0.05); }
        .header { background: linear-gradient(135deg, #1e3a8a, #2d5aa8); color: white; text-align: center; padding: 30px 20px; }
        .header h1 { font-size: 28px; margin: 0; font-weight: 700; }
        .header p { font-size: 16px; opacity: 0.9; margin: 10px 0 0; }
        .content { padding: 30px; line-height: 1.6; }
        .greeting { font-size: 18px; margin-bottom: 20px; }
        .subscription-box { background: #faf8eb; border-left: 4px solid #1e3a8a; border-radius: 10px; padding: 20px; margin: 25px 0; }
        .subscription-box h3 { color: #1e3a8a; margin-top: 0; font-size: 22px; font-weight: 600; }
        .info-item { margin: 15px 0; }
        .info-label { font-weight: bold; display: inline-block; width: 150px; }
        .important-box { background: #fff3cd; border-left: 4px solid #ffc107; border-radius: 10px; padding: 20px; margin: 25px 0; }
        .important-box h3 { color: #d35400; margin-top: 0; font-size: 20px; font-weight: 600; }
        .cta-button { display: block; width: 100%; max-width: 250px; background: #facc15; color: #1e3a8a; text-decoration: none; text-align: center; padding: 15px 20px; border-radius: 8px; font-weight: bold; font-size: 18px; margin: 25px auto; box-shadow: 0 4px 10px rgba(250, 204, 21, 0.3); transition: transform 0.2s, box-shadow 0.2s; }
        .cta-button:hover { transform: translateY(-2px); box-shadow: 0 6px 15px rgba(250, 204, 21, 0.4); }
        .footer { background: #1e3a8a; color: white; text-align: center; padding: 20px; font-size: 14px; }
        .footer p { margin: 5px 0; }
    </style>
</head>
<body>
    <div class=\"container\">
        <div class=\"header\">
            <h1>Subscription Confirmation</h1>
            <p>Thank you for your payment, {$payerName}!</p>
        </div>
        <div class=\"content\">
            <p class=\"greeting\">Hello {$payerName},</p>
            <p>Thank you for subscribing to our <strong>{$package} Package</strong> at NovaTech. Your payment has been successfully processed.</p>

            <div class=\"subscription-box\">
                <h3>Subscription Details</h3>
                <div class=\"info-item\">
                    <span class=\"info-label\">Package:</span>
                    <span>{$package} Package</span>
                </div>
                <div class=\"info-item\">
                    <span class=\"info-label\">Amount:</span>
                    <span>R{$amountFormatted} per month</span>
                </div>
                <div class=\"info-item\">
                    <span class=\"info-label\">Billing Cycle:</span>
                    <span>{$billingCycle}</span>
                </div>
                <div class=\"info-item\">
                    <span class=\"info-label\">Student Email:</span>
                    <span><a href=\"mailto:{$studentEmail}\">{$studentEmail}</a></span>
                </div>
            </div>

            <div class=\"important-box\">
                <h3>Important Information</h3>
                <p><strong>Monthly Renewal:</strong> Your subscription will automatically renew each month until you cancel.</p>
                <p><strong>Cancellation Policy:</strong> You can cancel your subscription at any time from your dashboard. However, please note that <strong>no refunds</strong> will be issued for partial months once payment has been processed.</p>
                <p><strong>Contact Us:</strong> If you have any questions or need assistance, please contact us at <a href=\"mailto:{$supportEmail}\">{$supportEmail}</a></p>
            </div>

            <p>You can manage your subscription, view payment history, and cancel your subscription anytime by logging into your dashboard.</p>

            <a href=\"{$login_url}\" class=\"cta-button\">Go to Dashboard</a>
        </div>
        <div class=\"footer\">
            <p>NovaTech Billing System</p>
            <p>Empowering students through quality education</p>
        </div>
    </div>
</body>
</html>
";
}
?>