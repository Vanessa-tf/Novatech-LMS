<?php
// Start session at the very beginning
session_start();

header('Content-Type: application/json');

// Connect to database
$host = 'localhost';
$dbname = 'novatech_db';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit;
}

// Include PHPMailer
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require 'PHPMailer/src/Exception.php';
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';

// Get POST data
$data = json_decode(file_get_contents('php://input'), true);

if (!isset($data['action'])) {
    echo json_encode(['success' => false, 'message' => 'No action specified']);
    exit;
}

$action = $data['action'];

try {
    if ($action === 'send_otp') {
        $username = trim($data['username']);
        
        // Check user in different tables
        $user = null;
        $userType = '';
        $email = '';
        $firstName = '';
        $surname = '';
        
        // 1. Check if it's a student email
        if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
            $stmt = $pdo->prepare("SELECT id, email, first_name, surname FROM students WHERE email = :email AND enrollment_confirmed = 1");
            $stmt->execute([':email' => $username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($user) {
                $userType = 'student';
                $email = $user['email'];
                $firstName = $user['first_name'];
                $surname = $user['surname'];
            }
        }
// 2. Check if it's a parent (using matric number)
if (!$user) {
    $stmt = $pdo->prepare("
        SELECT financier_email, financier_name, first_name, surname 
        FROM students 
        WHERE matric_exam_number = :matric_number AND financier_email IS NOT NULL AND financier_email != ''
    ");
    $stmt->execute([':matric_number' => $username]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($student && !empty($student['financier_email'])) {
        // Now find the parent record in financiers table using the email
        $stmt = $pdo->prepare("
            SELECT id, email, student_id
            FROM financiers 
            WHERE email = :email AND role = 'Parent'
        ");
        $stmt->execute([':email' => $student['financier_email']]);
        $parent = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($parent) {
            $userType = 'parent';
            $email = $student['financier_email']; // Parent's email
            
            // Use parent's name from financier_name column instead of student's name
            $parentName = $student['financier_name'];
            // Split the financier_name into first name and surname
            $nameParts = explode(' ', $parentName, 2);
            $firstName = $nameParts[0]; // First name of parent
            $surname = isset($nameParts[1]) ? $nameParts[1] : ''; // Surname of parent
            
            // We need both student info and parent ID for password update
            $user = [
                'id' => $parent['id'], // Parent ID for password update
                'email' => $student['financier_email'],
                'first_name' => $firstName,
                'surname' => $surname
            ];
        }
    }
}    
        // 3. Check if it's a teacher (using username)
        if (!$user) {
            $stmt = $pdo->prepare("SELECT id, email, first_name, last_name FROM users WHERE username = :username AND role = 'teacher' AND status = 'active'");
            $stmt->execute([':username' => $username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($user) {
                $userType = 'teacher';
                $email = $user['email'];
                $firstName = $user['first_name'];
                $surname = $user['last_name'];
            }
        }
        
        // 4. Check if it's a content developer (using username)
        if (!$user) {
            $stmt = $pdo->prepare("SELECT id, email, first_name, last_name FROM content_developers WHERE username = :username AND status = 'active'");
            $stmt->execute([':username' => $username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($user) {
                $userType = 'content_developer';
                $email = $user['email'];
                $firstName = $user['first_name'];
                $surname = $user['last_name'];
            }
        }
        
        // 5. Check if it's an admin (using username)
        if (!$user) {
            $stmt = $pdo->prepare("SELECT id, email, first_name, surname FROM admins WHERE username = :username AND status = 'active'");
            $stmt->execute([':username' => $username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($user) {
                $userType = 'admin';
                $email = $user['email'];
                $firstName = $user['first_name'];
                $surname = $user['surname'];
            }
        }
        
        if (!$user) {
            echo json_encode(['success' => false, 'message' => 'User not found. Please check your username, email or matric number.']);
            exit;
        }
        
        // Generate 6-digit OTP
        $otp = rand(100000, 999999);
        
        // Store OTP in session
        $_SESSION['reset_otp'] = $otp;
        $_SESSION['reset_username'] = $username;
        $_SESSION['reset_user_id'] = $user['id'];
        $_SESSION['reset_user_type'] = $userType;
        $_SESSION['reset_email'] = $email;
        $_SESSION['reset_expiry'] = time() + 900; // 15 minutes expiry
        
        // Send email with OTP
        sendResetEmail($email, $firstName, $otp);
        
        echo json_encode([
            'success' => true,
            'email' => $email,
            'message' => 'Reset code sent to your email'
        ]);
        
    } elseif ($action === 'verify_otp') {
        $username = trim($data['username']);
        $otp = $data['otp'];
        
        // Verify OTP
        if (!isset($_SESSION['reset_otp']) || !isset($_SESSION['reset_username']) || !isset($_SESSION['reset_expiry'])) {
            echo json_encode(['success' => false, 'message' => 'No reset request found. Please start over.']);
            exit;
        }
        
        if ($_SESSION['reset_username'] !== $username) {
            echo json_encode(['success' => false, 'message' => 'Invalid username for this reset request.']);
            exit;
        }
        
        if ($_SESSION['reset_expiry'] < time()) {
            echo json_encode(['success' => false, 'message' => 'Reset code has expired. Please request a new one.']);
            exit;
        }
        
        // Use strict comparison for OTP
        if ((int)$_SESSION['reset_otp'] !== (int)$otp) {
            echo json_encode(['success' => false, 'message' => 'Invalid reset code. Please check your email.']);
            exit;
        }
        
        // OTP is valid
        echo json_encode(['success' => true, 'message' => 'OTP verified']);
        
    } elseif ($action === 'update_password') {
        $username = trim($data['username']);
        $otp = $data['otp'];
        $newPassword = $data['new_password'];
        
        // Verify OTP again
        if (!isset($_SESSION['reset_otp']) || !isset($_SESSION['reset_username']) || !isset($_SESSION['reset_expiry'])) {
            echo json_encode(['success' => false, 'message' => 'No reset request found. Please start over.']);
            exit;
        }
        
        if ($_SESSION['reset_username'] !== $username) {
            echo json_encode(['success' => false, 'message' => 'Invalid username for this reset request.']);
            exit;
        }
        
        if ($_SESSION['reset_expiry'] < time()) {
            echo json_encode(['success' => false, 'message' => 'Reset code has expired. Please request a new one.']);
            exit;
        }
        
        // Use strict comparison for OTP
        if ((int)$_SESSION['reset_otp'] !== (int)$otp) {
            echo json_encode(['success' => false, 'message' => 'Invalid reset code. Please check your email.']);
            exit;
        }
        
        // Update password based on user type
        $userType = $_SESSION['reset_user_type'];
        $userId = $_SESSION['reset_user_id'];
        
        switch ($userType) {
            case 'student':
                $stmt = $pdo->prepare("UPDATE students SET password = :password WHERE id = :id");
                break;
            case 'parent':
                $stmt = $pdo->prepare("UPDATE financiers SET password = :password WHERE id = :id");
                break;
            case 'teacher':
                $stmt = $pdo->prepare("UPDATE users SET password = :password WHERE id = :id");
                break;
            case 'content_developer':
                $stmt = $pdo->prepare("UPDATE content_developers SET password = :password WHERE id = :id");
                break;
            case 'admin':
                $stmt = $pdo->prepare("UPDATE admins SET password = :password WHERE id = :id");
                break;
            default:
                echo json_encode(['success' => false, 'message' => 'Invalid user type']);
                exit;
        }
        
        $stmt->execute([
            ':password' => password_hash($newPassword, PASSWORD_DEFAULT),
            ':id' => $userId
        ]);
        
        // Clear session data
        unset($_SESSION['reset_otp']);
        unset($_SESSION['reset_username']);
        unset($_SESSION['reset_user_id']);
        unset($_SESSION['reset_user_type']);
        unset($_SESSION['reset_email']);
        unset($_SESSION['reset_expiry']);
        
        echo json_encode(['success' => true, 'message' => 'Password updated successfully']);
    }
    
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}

function sendResetEmail($toEmail, $firstName, $otp) {
    try {
        $mail = new PHPMailer(true);
        
        // Server settings
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = 'rumbidzochatsauka@gmail.com'; // Your Gmail
        $mail->Password   = 'wnhy egln ydbe ziny'; // Your App Password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;
        
        // Recipients
        $mail->setFrom('rumbidzochatsauka@gmail.com', 'NovaTech Password Reset');
        $mail->addAddress($toEmail, $firstName);
        
        // Content
        $mail->isHTML(true);
        $mail->Subject = 'NovaTech - Password Reset Code';
        $mail->Body    = "
        <div style='font-family: \"Poppins\", sans-serif; max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);'>
            <!-- Header -->
            <div style='background: linear-gradient(135deg, #1e3a8a, #3b82f6); padding: 30px; text-align: center; color: white;'>
                <h1 style='margin: 0; font-size: 28px;'>Password Reset Request</h1>
                <p style='margin: 10px 0 0; font-size: 18px;'>Hello $firstName, we received a request to reset your password</p>
            </div>
            <!-- Body -->
            <div style='padding: 30px; color: #333;'>
                <p>You requested to reset your password for your NovaTech account.</p>
                
                <div style='background: #f5f1e3; padding: 20px; border-radius: 8px; margin: 25px 0; border-left: 4px solid #1e3a8a; text-align: center;'>
                    <h3 style='color: #1e3a8a; margin: 0 0 15px;'>Your Reset Code</h3>
                    <p style='font-size: 32px; font-weight: bold; color: #facc15; background: #1e3a8a; padding: 15px; border-radius: 8px; display: inline-block; letter-spacing: 5px;'>$otp</p>
                    <p style='margin-top: 15px; font-size: 14px;'><em>This code will expire in 15 minutes</em></p>
                </div>
                
                <p>If you didn't request this, please ignore this email or contact our support team.</p>
                
                <p>Thank you for using NovaTech LMS!</p>
            </div>
            <!-- Footer -->
            <div style='background: #1e3a8a; padding: 20px; text-align: center; color: white; font-size: 14px;'>
                <p style='margin: 5px 0;'>NovaTech Password Reset System</p>
                <p style='margin: 5px 0; font-size: 12px;'>Helping you secure your educational journey</p>
            </div>
        </div>
        ";
        
        $mail->send();
        error_log("PASSWORD RESET EMAIL SENT SUCCESSFULLY to: $toEmail");
        
    } catch (Exception $e) {
        error_log("PASSWORD RESET EMAIL FAILED: {$mail->ErrorInfo}");
    }
}
?>