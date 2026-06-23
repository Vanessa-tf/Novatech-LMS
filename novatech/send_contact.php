<?php
// Use PHPMailer classes
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

// Include PHPMailer (adjust paths if your PHPMailer folder is elsewhere)
require 'PHPMailer/src/Exception.php';
require 'PHPMailer/src/PHPMailer.php';
require 'PHPMailer/src/SMTP.php';

// Start session to show success/error messages
session_start();

// Initialize error and success messages
$error = '';
$success = '';

// Check if form is submitted
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Get form data and sanitize
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $subject = trim($_POST['subject'] ?? '');
    $message = trim($_POST['message'] ?? '');

    // Validation
    if (empty($name)) {
        $error = "Please enter your name.";
    } elseif (empty($email)) {
        $error = "Please enter your email address.";
    } elseif (strpos($email, '@') === false) {
        $error = "Please enter a valid email address (must contain @).";
    } elseif (empty($subject) || $subject == "Select a subject") {
        $error = "Please select a subject.";
    } elseif (empty($message)) {
        $error = "Please enter your message.";
    }

    if (empty($error)) {
        try {
            $mail = new PHPMailer(true);

            // Server settings for Gmail
            $mail->isSMTP();
            $mail->Host       = 'smtp.gmail.com';
            $mail->SMTPAuth   = true;
            // Use the admissions email and its app password
            $mail->Username   = 'novatechadmisssions@gmail.com';
            $mail->Password   = 'ohsa hpry siwv dcsi'; 
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = 587;

            // Recipients
            $mail->setFrom($email, $name); // User's email and name
            $mail->addAddress('novatechadmissions@gmail.com', 'NovaTech Admissions'); // Send to admissions

            // Content
            $mail->isHTML(true);
            $mail->Subject = "Contact Form: " . htmlspecialchars($subject);
            $mail->Body    = "
                <h2 style='color: #1e3a8a;'>New Contact Form Submission</h2>
                <p><strong>Name:</strong> " . htmlspecialchars($name) . "</p>
                <p><strong>Email:</strong> " . htmlspecialchars($email) . "</p>
                <p><strong>Phone:</strong> " . htmlspecialchars($phone) . "</p>
                <p><strong>Subject:</strong> " . htmlspecialchars($subject) . "</p>
                <p><strong>Message:</strong></p>
                <p style='background: #f9fafb; padding: 15px; border-left: 4px solid #facc15;'>" . nl2br(htmlspecialchars($message)) . "</p>
                <hr>
                <p style='color: #666; font-size: 0.9em;'>Sent from NovaTech Contact Form</p>
            ";

            $mail->send();
            $success = "Your message has been sent successfully! We will get back to you soon.";
            // Clear form fields after success
            $_POST = array();
        } catch (Exception $e) {
            $error = "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $error ? 'Error' : ($success ? 'Success' : 'Contact Us'); ?> - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/contact.css">
    <style>
        .alert-success {
            background-color: #d1fae5;
            color: #065f46;
            padding: 1rem;
            border-radius: 0.5rem;
            margin-bottom: 1rem;
        }
        .alert-error {
            background-color: #fee2e2;
            color: #991b1b;
            padding: 1rem;
            border-radius: 0.5rem;
            margin-bottom: 1rem;
        }
    </style>
</head>
<body class="bg-light-beige">

    <!-- Header -->
    <header class="bg-white shadow-md">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center">
                    <img src="Images/ChatGPT Image Sep 15, 2025, 08_43_22 PM.png" alt="NovaTech Logo" class="h-20 w-auto"/>
                    <span class="ml-4 text-2xl font-bold text-navy">
                        <span class="logo-text">NovaTech FET</span>
                        <span class="logo-college"> College</span>
                    </span>
                </div>
                <nav class="hidden md:flex space-x-8">
                    <a href="index.php" class="text-navy hover:text-gold font-medium">Home</a>
                    <a href="Subjects.html" class="text-navy hover:text-gold font-medium">Subjects</a>
                    <a href="packages.php" class="text-navy hover:text-gold font-medium">Packages</a>
                    <a href="about.php" class="text-navy hover:text-gold font-medium">About Us</a>
                    <a href="contact.php" class="text-navy hover:text-gold font-medium">Contact Us</a>
                </nav>
                <div class="flex items-center space-x-4">
                    <a href="enroll.php" class="px-6 py-3 bg-gold text-navy font-bold rounded-lg hover:bg-yellow-500 transition">Enroll Now</a>
                    <button class="md:hidden focus:outline-none">
                        <i data-feather="menu" class="text-navy"></i>
                    </button>
                </div>
            </div>
        </div>
    </header>

    <!-- Result Section -->
    <section class="py-16 bg-white">
        <div class="container mx-auto px-6">
            <div class="max-w-2xl mx-auto bg-beige p-8 rounded-xl shadow-lg text-center">
                <?php if ($success): ?>
                    <div class="alert-success">
                        <h3 class="text-xl font-bold mb-2">✅ Success!</h3>
                        <p><?php echo htmlspecialchars($success); ?></p>
                    </div>
                    <a href="contact.php" class="mt-4 inline-block px-6 py-3 bg-gold text-navy font-bold rounded-lg hover:bg-yellow-500 transition">Send Another Message</a>
                <?php elseif ($error): ?>
                    <div class="alert-error">
                        <h3 class="text-xl font-bold mb-2">❌ Error</h3>
                        <p><?php echo htmlspecialchars($error); ?></p>
                    </div>
                    <a href="javascript:history.back()" class="mt-4 inline-block px-6 py-3 bg-gold text-navy font-bold rounded-lg hover:bg-yellow-500 transition">Go Back & Fix</a>
                <?php else: ?>
                    <h3 class="text-xl font-bold text-navy mb-4">Something went wrong.</h3>
                    <a href="contact.php" class="px-6 py-3 bg-gold text-navy font-bold rounded-lg hover:bg-yellow-500 transition">Try Again</a>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- Footer (simplified for this page) -->
    <footer class="bg-navy text-white py-6">
        <div class="container mx-auto px-6 text-center">
            <p>&copy; 2025 NovaTech FET College. All Rights Reserved.</p>
        </div>
    </footer>

</body>
</html>