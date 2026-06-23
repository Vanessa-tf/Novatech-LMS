<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require 'PHPMailer/src/Exception.php';
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';

$mail = new PHPMailer(true);

try {
    // Server settings
    $mail->isSMTP();
    $mail->Host       = 'smtp.gmail.com';  // Gmail SMTP
    $mail->SMTPAuth   = true;
    $mail->Username   = 'rumbidzochatsauka@gmail.com'; // YOUR EMAIL
    $mail->Password   = 'wnhy egln ydbe ziny';    // WE'LL MAKE THIS LATER
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = 587;

    // Recipients
    $mail->setFrom('your-email@gmail.com', 'LMS System');
    $mail->addAddress('test@example.com'); // Add a recipient

    // Content
    $mail->isHTML(true);
    $mail->Subject = 'Test Email from LMS';
    $mail->Body    = '<h3>Hello Baby!</h3><p>This is a test email from your LMS system.</p>';

    $mail->send();
    echo '✅ Email sent successfully!';
} catch (Exception $e) {
    echo "❌ Email could not be sent. Mailer Error: {$mail->ErrorInfo}";
}
?>