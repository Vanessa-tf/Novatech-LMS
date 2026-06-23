<?php
header('Content-Type: application/json');

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

// Include PHPMailer
require 'PHPMailer/src/Exception.php';
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';

// Get POST data
$data = json_decode(file_get_contents('php://input'), true);

if (!$data || !isset($data['email']) || !isset($data['otp'])) {
    echo json_encode(['success' => false, 'message' => 'Missing data']);
    exit;
}

$email = $data['email'];
$otp = $data['otp'];

try {
    $mail = new PHPMailer(true);

    // Server settings
    $mail->isSMTP();
    $mail->Host       = 'smtp.gmail.com';
    $mail->SMTPAuth   = true;
    $mail->Username   = 'rumbidzochatsauka@gmail.com';        
    $mail->Password   = 'wnhy egln ydbe ziny';           
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = 587;

    // Recipients
    $mail->setFrom('rumbidzochatsauka@gmail.com', 'NovaTech Enrollment System');
    $mail->addAddress($email);

    // Content
    $mail->isHTML(true);
    $mail->Subject = 'Your NovaTech Enrollment OTP';
    $mail->Body    = "
        <h2 style='color: #1e3a8a;'>Novatech Enrollment OTP</h2>
        <p>Hello,</p>
        <p>Your One-Time Password (OTP) for NovaTech enrollment is:</p>
        <div style='font-size: 24px; font-weight: bold; color: #facc15; background: #1e3a8a; padding: 15px; display: inline-block; border-radius: 5px;'>
            $otp
        </div>
        <p>This OTP is valid for 10 minutes.</p>
        <p>If you didn't request this, please ignore this email.</p>
        <hr>
        <p style='color: #666; font-size: 0.9em;'>NovaTech Enrollment System</p>
    ";

    $mail->send();
    echo json_encode(['success' => true, 'message' => 'OTP sent successfully']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => "Mailer Error: {$mail->ErrorInfo}"]);
}
?>