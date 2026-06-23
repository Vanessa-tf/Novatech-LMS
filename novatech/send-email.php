<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require 'PHPMailer/Exception.php';
require 'PHPMailer/PHPMailer.php';
require 'PHPMailer/SMTP.php';

function sendEmail($to, $subject, $body) {
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = 'rumbidzochatsauka@gmail.com';
        $mail->Password   = 'wnhy egln ydbe ziny'; // App password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;

        $mail->setFrom('noreply@novatechfet.co.za', 'NovaTech FET College');
        $mail->addAddress($to);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->AltBody = strip_tags($body);

        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Email Error: " . $mail->ErrorInfo);
        return false;
    }
}

function generateSecurePassword($length = 10) {
    $uppercase = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $lowercase = 'abcdefghijklmnopqrstuvwxyz';
    $numbers   = '0123456789';
    $special   = '!@#$%^&*()_+-=[]{}|;:,.<>?';
    $all       = $uppercase . $lowercase . $numbers . $special;

    // Ensure at least one character from each group
    $password = 
        $uppercase[random_int(0, strlen($uppercase) - 1)] .
        $lowercase[random_int(0, strlen($lowercase) - 1)] .
        $numbers[random_int(0, strlen($numbers) - 1)] .
        $special[random_int(0, strlen($special) - 1)];

    // Fill the rest randomly
    for ($i = 4; $i < $length; $i++) {
        $password .= $all[random_int(0, strlen($all) - 1)];
    }

    // Shuffle to avoid predictable pattern
    return str_shuffle($password);
}

function sendRegistrationEmail($email, $first_name, $last_name, $role, $temp_password = null, $login_username = null) {
    $login_url = "https://yourdomain.com/login.php";
    $support_email = "support@novatechfet.co.za";

    $role_info = match($role) {
        'student' => "You are registered as a Student. You can access courses, live lessons, and study materials.",
        'teacher' => "You are registered as a Teacher. You will receive further instructions on course assignments.",
        'developer' => "You are registered as a Content Developer. Please log in to start uploading course content.",
        'admin' => "You are registered as an Administrator. You have full access to the admin dashboard.",
        default => "You have been granted access to the NovaTech FET College system."
    };

    $display_username = $login_username ?: $email;

    $body = "
    <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 20px auto; padding: 20px; border: 1px solid #eee; border-radius: 10px;'>
        <h2 style='color: #1e3a6c;'>Welcome to NovaTech FET College!</h2>
        <p>Dear <strong>{$first_name} {$last_name}</strong>,</p>
        <p>Your account has been successfully created.</p>
        <p><strong>Role:</strong> " . ucfirst($role) . "</p>
        <p><strong>Username:</strong> {$display_username}</p>";

    if ($temp_password) {
        $body .= "<p><strong>Temporary Password:</strong> {$temp_password}</p>
                  <p>Please log in and change your password immediately.</p>";
    }

    $body .= "
        <p>{$role_info}</p>
        <p><a href='{$login_url}' style='display: inline-block; background-color: #fbbf24; color: #1e3a6c; padding: 10px 20px; text-decoration: none; border-radius: 5px; font-weight: bold;'>Go to Login</a></p>
        <p>If you did not request this account, please contact us at {$support_email}.</p>
        <hr>
        <p style='font-size: 12px; color: #666;'>This is an automated message. Please do not reply.</p>
    </div>";

    return sendEmail($email, "Your NovaTech FET College Account", $body);
}
?>