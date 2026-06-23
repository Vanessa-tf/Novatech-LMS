<?php
// Start session first
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Database connection
include(__DIR__ . "/includes/db.php");

// Set default active tab to help if we're coming from a case submission
$default_tab = 'profile';
if (isset($_POST['action']) && $_POST['action'] === 'log_case') {
    $default_tab = 'help';
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'update_profile':
                $_SESSION['first_name'] = trim($_POST['first_name']);
                $_SESSION['last_name'] = trim($_POST['last_name']);
                $_SESSION['email'] = trim($_POST['email']);
                $_SESSION['phone'] = trim($_POST['phone']);
                $_SESSION['bio'] = trim($_POST['bio']);
                
                // Update profile in database
                $user_id = $_SESSION['user_id'] ?? 1; // Default to admin user for demo
                $stmt = $pdo->prepare("UPDATE content_developers SET first_name = ?, last_name = ?, email = ?, phone = ? WHERE id = ?");
                $stmt->execute([$_SESSION['first_name'], $_SESSION['last_name'], $_SESSION['email'], $_SESSION['phone'], $user_id]);
                
                $success_message = "Profile updated successfully!";
                break;
                
            case 'update_password':
                $new_password = $_POST['new_password'];
                $confirm_password = $_POST['confirm_password'];
                
                // Validate password requirements
                $password_errors = validatePassword($new_password);
                
                if (!empty($password_errors)) {
                    $error_message = implode('<br>', $password_errors);
                } elseif ($new_password !== $confirm_password) {
                    $error_message = "Passwords do not match!";
                } else {
                    // Hash the new password
                    $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                    
                    // Update password in database
                    $user_id = $_SESSION['user_id'] ?? 1; // Default to admin user for demo
                    $stmt = $pdo->prepare("UPDATE content_developers SET password = ? WHERE id = ?");
                    
                    if ($stmt->execute([$hashed_password, $user_id])) {
                        $success_message = "Password updated successfully!";
                    } else {
                        $error_message = "Failed to update password. Please try again.";
                    }
                }
                break;
                
            case 'log_case':
                $subject = $_POST['subject'] ?? '';
                $description = $_POST['description'] ?? '';
                $category = $_POST['category'] ?? 'Other';
                $priority = $_POST['priority'] ?? 'Medium';
                
                if (!empty($subject) && !empty($description)) {
                    // Generate case number for content developer
                    $case_number = 'CONTENT-' . date('Ymd') . '-' . rand(1000, 9999);
                    
                    try {
                        $user_id = $_SESSION['user_id'] ?? 1;
                        
                        // Modified query to work with content developers (no student_id foreign key constraint)
                        $stmt = $pdo->prepare("
                            INSERT INTO support_cases (case_number, subject, description, category, priority, status, logged_by_role) 
                            VALUES (:case_number, :subject, :description, :category, :priority, 'Open', 'content_developer')
                        ");
                        
                        $stmt->execute([
                            ':case_number' => $case_number,
                            ':subject' => $subject,
                            ':description' => $description,
                            ':category' => $category,
                            ':priority' => $priority
                        ]);
                        
                        $case_success = "Case logged successfully! Case Number: " . $case_number;
                        $default_tab = 'help'; // Stay on help tab after submission
                    } catch (Exception $e) {
                        $case_error = "Error logging case: " . $e->getMessage();
                        $default_tab = 'help'; // Stay on help tab even on error
                    }
                } else {
                    $case_error = "Please fill in all required fields";
                    $default_tab = 'help'; // Stay on help tab even on error
                }
                break;
        }
    }
}

// Get content developer's cases
$user_id = $_SESSION['user_id'] ?? 1;
$stmt = $pdo->prepare("
    SELECT * FROM support_cases 
    WHERE logged_by_role = 'content_developer'
    ORDER BY created_at DESC
");
$stmt->execute();
$cases = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Password validation function
function validatePassword($password) {
    $errors = [];
    
    if (strlen($password) < 8) {
        $errors[] = "Password must be at least 8 characters long";
    }
    if (!preg_match('/[a-z]/', $password)) {
        $errors[] = "Password must contain at least one lowercase letter";
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $errors[] = "Password must contain at least one uppercase letter";
    }
    if (!preg_match('/[0-9]/', $password)) {
        $errors[] = "Password must contain at least one number";
    }
    if (!preg_match('/[!@#$%^&*]/', $password)) {
        $errors[] = "Password must contain at least one special character (!@#$%^&*)";
    }
    
    return $errors;
}

// Get user details from database
$user_id = $_SESSION['user_id'] ?? 1; // Default to admin user for demo
$stmt = $pdo->prepare("SELECT * FROM content_developers WHERE id = ?");
$stmt->execute([$user_id]);
$user_data = $stmt->fetch(PDO::FETCH_ASSOC);

// Get user details from session or database
$display_name = ($_SESSION['first_name'] ?? $user_data['first_name'] ?? 'Content') . ' ' . ($_SESSION['last_name'] ?? $user_data['last_name'] ?? 'Developer');
$first_name = $_SESSION['first_name'] ?? $user_data['first_name'] ?? 'Content';
$last_name = $_SESSION['last_name'] ?? $user_data['last_name'] ?? 'Developer';
$initials = strtoupper(substr($first_name, 0, 1) . substr($last_name, 0, 1));
$user_email = $_SESSION['email'] ?? $user_data['email'] ?? "contentdeveloper@novatech.edu";
$user_phone = $_SESSION['phone'] ?? $user_data['phone'] ?? "+27 11 123 4567";
$user_bio = $_SESSION['bio'] ?? "Passionate educator creating engaging learning materials for FET students.";

// Notification settings from session
$notifications = $_SESSION['notifications'] ?? [
    'email_new_students' => true,
    'email_material_feedback' => true,
    'email_lesson_reminders' => true,
    'email_system_updates' => false,
    'push_lesson_starts' => true,
    'push_new_feedback' => true,
    'push_system_alerts' => true,
    'sms_urgent_only' => true
];

// System preferences from session
$theme = $_SESSION['theme'] ?? 'light';
$language = $_SESSION['language'] ?? 'en';
$timezone = $_SESSION['timezone'] ?? 'Africa/Johannesburg';
$date_format = $_SESSION['date_format'] ?? 'Y-m-d';
$items_per_page = $_SESSION['items_per_page'] ?? 20;
?>
<!DOCTYPE html>
<html lang="<?php echo $language; ?>" data-theme="<?php echo $theme; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings - Content Developer Dashboard - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- Google Translate -->
    <script type="text/javascript">
        function googleTranslateElementInit() {
            new google.translate.TranslateElement({
                pageLanguage: '<?php echo $language; ?>',
                includedLanguages: 'en,af,zu,xh,st,tn,ss,ve,ts,nr,nso',
                layout: google.translate.TranslateElement.InlineLayout.SIMPLE
            }, 'google_translate_element');
        }
    </script>
    <script type="text/javascript" src="//translate.google.com/translate_a/element.js?cb=googleTranslateElementInit"></script>
    
    <style>
        :root {
            --navy: #1e3a6c;
            --gold: #fbbf24;
            --beige: #f5f5dc;
            --purple: #7c3aed;
            --dark-green: #065f46;
            --dark-bg: #0f172a;
            --dark-card: #1e293b;
            --dark-text: #e2e8f0;
        }
        
        body { font-family: 'Poppins', sans-serif; }
        
        /* Light Theme */
        [data-theme="light"] {
            --bg-primary: var(--beige);
            --bg-secondary: white;
            --text-primary: var(--navy);
            --text-secondary: #6b7280;
            --border-color: #d1d5db;
        }
        
        /* Dark Theme */
        [data-theme="dark"] {
            --bg-primary: var(--dark-bg);
            --bg-secondary: var(--dark-card);
            --text-primary: var(--dark-text);
            --text-secondary: #94a3b8;
            --border-color: #475569;
        }
        
        [data-theme="dark"] body {
            background-color: var(--dark-bg);
            color: var(--dark-text);
        }
        
        [data-theme="dark"] .bg-beige {
            background-color: var(--dark-bg);
        }
        
        [data-theme="dark"] .bg-white {
            background-color: var(--dark-card);
        }
        
        [data-theme="dark"] .text-navy {
            color: var(--dark-text);
        }
        
        [data-theme="dark"] .text-gray-600 {
            color: var(--text-secondary);
        }
        
        [data-theme="dark"] .border-gray-300 {
            border-color: var(--border-color);
        }
        
        [data-theme="dark"] input, [data-theme="dark"] select, [data-theme="dark"] textarea {
            background-color: var(--dark-bg);
            color: var(--dark-text);
            border-color: var(--border-color);
        }
        
        [data-theme="dark"] .bg-purple {
            background-color: var(--dark-green);
        }
        
        [data-theme="dark"] .hover\\:bg-gray-100:hover {
            background-color: #374151;
        }
        
        .bg-navy { background-color: var(--navy); }
        .bg-gold { background-color: var(--gold); }
        .bg-beige { background-color: var(--bg-primary); }
        .bg-purple { background-color: var(--purple); }
        .text-navy { color: var(--text-primary); }
        .text-gold { color: var(--gold); }
        .text-purple { color: var(--purple); }
        .border-gold { border-color: var(--gold); }
        
        .settings-card {
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            border-radius: 1rem;
            background-color: var(--bg-secondary);
        }
        .settings-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 16px rgba(0, 0, 0, 0.1);
        }
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar {
                position: fixed;
                left: -300px;
                z-index: 1000;
                height: 100vh;
            }
            .sidebar.active { left: 0; }
            .overlay {
                display: none;
                position: fixed;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: rgba(0, 0, 0, 0.5);
                z-index: 999;
            }
            .overlay.active { display: block; }
        }
        .toggle-switch {
            position: relative;
            display: inline-block;
            width: 44px;
            height: 24px;
        }
        .toggle-switch input {
            opacity: 0;
            width: 0;
            height: 0;
        }
        .slider {
            position: absolute;
            cursor: pointer;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-color: #ccc;
            transition: .4s;
            border-radius: 24px;
        }
        .slider:before {
            position: absolute;
            content: "";
            height: 18px;
            width: 18px;
            left: 3px;
            bottom: 3px;
            background-color: white;
            transition: .4s;
            border-radius: 50%;
        }
        input:checked + .slider {
            background-color: var(--purple);
        }
        [data-theme="dark"] input:checked + .slider {
            background-color: var(--dark-green);
        }
        input:checked + .slider:before {
            transform: translateX(20px);
        }
        
        #cameraPreview {
            width: 100%;
            max-width: 300px;
            height: 200px;
            object-fit: cover;
            border-radius: 8px;
        }
        
        .photo-preview {
            width: 80px;
            height: 80px;
            object-fit: cover;
            border-radius: 50%;
        }

        /* Password validation styles */
        .password-requirement {
            font-size: 0.75rem;
            margin-bottom: 0.25rem;
            display: flex;
            align-items: center;
        }
        
        .password-requirement.valid {
            color: #10b981;
        }
        
        .password-requirement.invalid {
            color: #ef4444;
        }
        
        .password-match {
            font-size: 0.75rem;
            margin-top: 0.25rem;
        }
        
        .password-match.valid {
            color: #10b981;
        }
        
        .password-match.invalid {
            color: #ef4444;
        }
        
        .password-input-container {
            position: relative;
        }
        
        .password-toggle {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #6b7280;
            cursor: pointer;
        }

        /* Case Management Styles */
        .priority-high { border-left: 4px solid #dc3545; }
        .priority-medium { border-left: 4px solid #ffc107; }
        .priority-low { border-left: 4px solid #28a745; }
        .priority-urgent { border-left: 4px solid #6f42c1; }
        
        .status-open { color: #dc3545; font-weight: bold; }
        .status-in-progress { color: #ffc107; font-weight: bold; }
        .status-resolved { color: #28a745; font-weight: bold; }
        .status-closed { color: #6c757d; font-weight: bold; }

        /* Notification Widget Styles */
        .notification-dropdown {
            display: none;
            position: absolute;
            top: 100%;
            right: 0;
            width: 400px;
            max-height: 500px;
            overflow-y: auto;
            background: white;
            border-radius: 8px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.15);
            z-index: 1000;
            margin-top: 10px;
        }

        .notification-dropdown.active {
            display: block;
        }

        .notification-item {
            padding: 12px 16px;
            border-bottom: 1px solid #e5e7eb;
            cursor: pointer;
            transition: background-color 0.2s;
        }

        .notification-item:hover {
            background-color: #f9fafb;
        }

        .notification-item.unread {
            background-color: #fef3c7;
            border-left: 3px solid var(--gold);
        }

        .notification-icon {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
        }

        .notification-badge {
            position: absolute;
            top: -5px;
            right: -5px;
            background: #ef4444;
            color: white;
            border-radius: 10px;
            padding: 2px 6px;
            font-size: 11px;
            font-weight: bold;
            min-width: 18px;
            text-align: center;
        }

        .filter-tab {
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 13px;
            color: #6b7280;
            background: transparent;
            border: none;
            cursor: pointer;
            transition: all 0.2s;
        }

        .filter-tab:hover {
            background: #e5e7eb;
        }

        .filter-tab.active {
            background: var(--gold);
            color: var(--navy);
            font-weight: 600;
        }
    </style>
</head>
<body class="bg-beige">
    <div class="overlay" id="overlay"></div>
    
    <!-- Success Message -->
    <?php if (isset($success_message)): ?>
    <div id="successMessage" class="fixed top-4 right-4 z-50 bg-green-500 text-white px-6 py-3 rounded-lg shadow-lg">
        <?php echo htmlspecialchars($success_message); ?>
    </div>
    <script>
        setTimeout(() => {
            const successMsg = document.getElementById('successMessage');
            if (successMsg) successMsg.style.display = 'none';
        }, 3000);
    </script>
    <?php endif; ?>
    
    <!-- Error Message -->
    <?php if (isset($error_message)): ?>
    <div id="errorMessage" class="fixed top-4 right-4 z-50 bg-red-500 text-white px-6 py-3 rounded-lg shadow-lg">
        <?php echo $error_message; ?>
    </div>
    <script>
        setTimeout(() => {
            const errorMsg = document.getElementById('errorMessage');
            if (errorMsg) errorMsg.style.display = 'none';
        }, 5000);
    </script>
    <?php endif; ?>
    
    <!-- Sidebar -->
    <div class="sidebar bg-navy text-white w-64 fixed h-screen overflow-y-auto" id="sidebar">
        <div class="p-6">
            <div class="flex items-center justify-between mb-10">
                <div class="flex items-center">
                    <img src="Images/ChatGPT Image Sep 15, 2025, 08_43_22 PM.png" alt="NovaTech Logo" class="h-10 w-auto"/>
                    <span class="ml-3 text-xl font-bold">NovaTech FET <span class="text-gold">College</span></span>
                </div>
                <button class="text-white md:hidden" id="closeSidebar">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="mb-8 p-4 bg-white bg-opacity-10 rounded-lg">
                <div class="flex items-center">
                    <div class="w-12 h-12 bg-purple rounded-full flex items-center justify-center mr-3">
                        <span class="text-white font-bold"><?php echo $initials; ?></span>
                    </div>
                    <div>
                        <h3 class="font-semibold"><?php echo htmlspecialchars($display_name); ?></h3>
                        <p class="text-sm mt-1">Content Developer</p>
                    </div>
                </div>
            </div>
            <nav>
                <ul class="space-y-2">
                    <li>
                        <a href="content_dashboard.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-tachometer-alt mr-3"></i>
                            <span>Dashboard</span>
                        </a>
                    </li>
                    <li>
                        <a href="course_content_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-book mr-3"></i>
                            <span>Courses</span>
                        </a>
                    </li>
                    <li>
                        <a href="mock_exams_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-file-alt mr-3"></i>
                            <span>Mock Exams</span>
                        </a>
                    </li>
                    <li>
                        <a href="study_materials_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-book-open mr-3"></i>
                            <span>Study Materials</span>
                        </a>
                    </li>
                    <li>
                        <a href="past_papers_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-file-pdf mr-3"></i>
                            <span>Past Papers</span>
                        </a>
                    </li>
                    <li>
                        <a href="settings_cont_dev.php" class="flex items-center p-2 rounded-lg bg-purple text-white">
                            <i class="fas fa-cog mr-3"></i>
                            <span>Settings</span>
                        </a>
                    </li>
                    <li>
                        <a href="logout.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-sign-out-alt mr-3"></i>
                            <span>Logout</span>
                        </a>
                    </li>
                </ul>
            </nav>
        </div>
    </div>
    
    <!-- Main Content -->
    <div class="md:ml-64">
        <!-- Header -->
        <header class="bg-white shadow-md">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton">
                        <i class="fas fa-bars"></i>
                    </button>

                    <h1 class="text-xl font-bold text-navy">Settings</h1>
                    <div class="flex items-center space-x-4">
                        <!-- Real-time Notification Widget -->
                        <div class="relative" id="notificationWidget">
                            <!-- Bell Icon with Badge -->
                            <button onclick="toggleNotifications()" class="relative p-2 text-navy hover:text-gold transition">
                                <i class="fas fa-bell text-2xl"></i>
                                <span id="notificationBadge" class="notification-badge" style="display: none;">0</span>
                            </button>

                            <!-- Notification Dropdown -->
                            <div id="notificationDropdown" class="notification-dropdown">
                                <!-- Header -->
                                <div class="p-4 border-b border-gray-200 bg-gray-50">
                                    <div class="flex justify-between items-center">
                                        <h3 class="font-bold text-navy">Notifications</h3>
                                        <button onclick="markAllAsRead()" class="text-sm text-gold hover:text-yellow-600 font-semibold">
                                            Mark all read
                                        </button>
                                    </div>
                                    <!-- Filter Tabs -->
                                    <div class="flex space-x-2 mt-3">
                                        <button onclick="filterNotifications('all')" class="filter-tab active" data-filter="all">
                                            All
                                        </button>
                                        <button onclick="filterNotifications('unread')" class="filter-tab" data-filter="unread">
                                            Unread
                                        </button>
                                    </div>
                                </div>

                                <!-- Notifications List -->
                                <div id="notificationsList" class="divide-y divide-gray-200">
                                    <!-- Notifications will be loaded here -->
                                    <div class="p-8 text-center text-gray-500">
                                        <i class="fas fa-spinner fa-spin text-2xl mb-2"></i>
                                        <p>Loading notifications...</p>
                                    </div>
                                </div>

                                <!-- Footer -->
                                <div class="p-3 border-t border-gray-200 bg-gray-50 text-center">
                                    <a href="notifications_cont_dev.php" class="text-sm text-navy hover:text-gold font-semibold">
                                        View all notifications
                                    </a>
                                </div>
                            </div>
                        </div>

                        <div class="hidden md:block">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-purple rounded-full flex items-center justify-center mr-2">
                                    <span class="text-white font-bold text-sm"><?php echo $initials; ?></span>
                                </div>
                                <span class="text-navy"><?php echo htmlspecialchars(explode(' ', $display_name)[0]); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>
        
        <!-- Main Content -->
        <main class="container mx-auto px-6 py-8">
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <!-- Settings Navigation -->
                <div class="bg-white rounded-xl shadow-lg p-6 settings-card h-fit">
                    <h2 class="text-lg font-bold text-navy mb-4">Settings Menu</h2>
                    <nav class="space-y-2">
                        <button class="w-full flex items-center p-3 rounded-lg text-navy hover:bg-gray-100 transition setting-tab" data-tab="profile">
                            <i class="fas fa-user mr-3"></i>
                            <span>Profile Information</span>
                        </button>
                        
                        <button class="w-full flex items-center p-3 rounded-lg text-navy hover:bg-gray-100 transition setting-tab" data-tab="security">
                            <i class="fas fa-shield-alt mr-3"></i>
                            <span>Security</span>
                        </button>
                        
                        <button class="w-full flex items-center p-3 rounded-lg text-navy hover:bg-gray-100 transition setting-tab" data-tab="help">
                            <i class="fas fa-clipboard-list mr-3"></i>
                            <span>Log Cases</span>
                        </button>
                    </nav>
                </div>
                
                <!-- Settings Content -->
                <div class="lg:col-span-2">
                    <!-- Profile Information Tab -->
                    <div id="profile-content" class="settings-content">
                        <div class="bg-white rounded-xl shadow-lg p-6 settings-card">
                            <h2 class="text-xl font-bold text-navy mb-6">Profile Information</h2>
                            <div class="flex items-center mb-6">
                                <div class="w-20 h-20 bg-purple rounded-full flex items-center justify-center mr-6 relative" id="profilePhotoContainer">
                                    <span class="text-white font-bold text-2xl" id="profileInitials"><?php echo $initials; ?></span>
                                    <img id="profilePhoto" class="photo-preview hidden" alt="Profile Photo">
                                </div>
                                <div>
                                    <button type="button" class="bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition mr-2" onclick="openCamera()">
                                        <i class="fas fa-camera mr-2"></i>Take Photo
                                    </button>
                                    <button type="button" class="bg-gray-200 text-gray-700 px-4 py-2 rounded-lg hover:bg-gray-300 transition" onclick="removePhoto()">
                                        Remove Photo
                                    </button>
                                </div>
                            </div>
                            
                            <!-- Camera Modal -->
                            <div id="cameraModal" class="fixed inset-0 bg-black bg-opacity-50 hidden flex items-center justify-center z-50">
                                <div class="bg-white rounded-xl p-6 w-full max-w-md mx-4">
                                    <h3 class="text-lg font-bold text-navy mb-4">Take Profile Photo</h3>
                                    <video id="cameraPreview" autoplay playsinline class="mb-4"></video>
                                    <canvas id="photoCanvas" class="hidden"></canvas>
                                    <div class="flex space-x-2">
                                        <button onclick="capturePhoto()" class="flex-1 bg-purple text-white py-2 px-4 rounded-lg hover:bg-indigo-700 transition">
                                            <i class="fas fa-camera mr-2"></i>Capture
                                        </button>
                                        <button onclick="closeCamera()" class="flex-1 bg-gray-200 text-gray-700 py-2 px-4 rounded-lg hover:bg-gray-300 transition">
                                            Cancel
                                        </button>
                                    </div>
                                </div>
                            </div>
                            
                            <form method="POST" class="space-y-4">
                                <input type="hidden" name="action" value="update_profile">
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">First Name</label>
                                        <input type="text" name="first_name" value="<?php echo htmlspecialchars($first_name); ?>" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">Last Name</label>
                                        <input type="text" name="last_name" value="<?php echo htmlspecialchars($last_name); ?>" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                                    </div>
                                </div>
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">Email Address</label>
                                        <input type="email" name="email" value="<?php echo htmlspecialchars($user_email); ?>" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">Phone Number</label>
                                        <input type="tel" name="phone" value="<?php echo htmlspecialchars($user_phone); ?>" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Bio</label>
                                    <textarea name="bio" rows="4" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent"><?php echo htmlspecialchars($user_bio); ?></textarea>
                                </div>
                                <div class="flex justify-end space-x-3">
                                    <button type="button" class="px-6 py-2 bg-gray-200 text-gray-700 rounded-lg hover:bg-gray-300 transition" onclick="location.reload()">
                                        Cancel
                                    </button>
                                    <button type="submit" class="px-6 py-2 bg-purple text-white rounded-lg hover:bg-indigo-700 transition">
                                        Save Changes
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                    
                    <!-- Security Tab -->
                    <div id="security-content" class="settings-content hidden">
                        <div class="bg-white rounded-xl shadow-lg p-6 settings-card">
                            <h2 class="text-xl font-bold text-navy mb-6">Security Settings</h2>
                            <div class="space-y-6">
                                <!-- Change Password -->
                                <div class="border-b border-gray-200 pb-6">
                                    <h3 class="text-lg font-semibold text-navy mb-4">Change Password</h3>
                                    <form method="POST" class="space-y-4" onsubmit="return validatePasswordForm(event)">
                                        <input type="hidden" name="action" value="update_password">
                                        
                                        <div>
                                            <label class="block text-sm font-medium text-gray-700 mb-1">New Password</label>
                                            <div class="password-input-container">
                                                <input type="password" id="newPassword" name="new_password" class="w-full p-3 pr-10 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required oninput="validatePasswordRequirements()">
                                                <button type="button" class="password-toggle" onclick="togglePasswordVisibility('newPassword', this)">
                                                    <i class="fas fa-eye"></i>
                                                </button>
                                            </div>
                                            <div id="passwordRequirements" class="mt-2">
                                                <div class="password-requirement invalid" id="reqLength">
                                                    <i class="fas fa-circle mr-1" style="font-size: 0.5rem;"></i>
                                                    At least 8 characters
                                                </div>
                                                <div class="password-requirement invalid" id="reqLowercase">
                                                    <i class="fas fa-circle mr-1" style="font-size: 0.5rem;"></i>
                                                    At least one lowercase letter
                                                </div>
                                                <div class="password-requirement invalid" id="reqUppercase">
                                                    <i class="fas fa-circle mr-1" style="font-size: 0.5rem;"></i>
                                                    At least one uppercase letter
                                                </div>
                                                <div class="password-requirement invalid" id="reqNumber">
                                                    <i class="fas fa-circle mr-1" style="font-size: 0.5rem;"></i>
                                                    At least one number
                                                </div>
                                                <div class="password-requirement invalid" id="reqSpecial">
                                                    <i class="fas fa-circle mr-1" style="font-size: 0.5rem;"></i>
                                                    At least one special character (!@#$%^&*)
                                                </div>
                                            </div>
                                        </div>
                                        
                                        <div>
                                            <label class="block text-sm font-medium text-gray-700 mb-1">Confirm New Password</label>
                                            <div class="password-input-container">
                                                <input type="password" id="confirmPassword" name="confirm_password" class="w-full p-3 pr-10 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required oninput="checkPasswordMatch()">
                                                <button type="button" class="password-toggle" onclick="togglePasswordVisibility('confirmPassword', this)">
                                                    <i class="fas fa-eye"></i>
                                                </button>
                                            </div>
                                            <div id="passwordMatch" class="password-match invalid mt-1">
                                                <i class="fas fa-circle mr-1" style="font-size: 0.5rem;"></i>
                                                Passwords must match
                                            </div>
                                        </div>
                                        
                                        <button type="submit" class="bg-purple text-white px-6 py-2 rounded-lg hover:bg-indigo-700 transition">
                                            Update Password
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Help & Support Tab -->
                    <div id="help-content" class="settings-content hidden">
                        <div class="bg-white rounded-xl shadow-lg p-6 settings-card">
                            <h2 class="text-xl font-bold text-navy mb-6">Log Cases</h2>
                            <div class="space-y-6">
                                
                                <!-- Success/Error Messages for Cases -->
                                <?php if (isset($case_success)): ?>
                                    <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
                                        <?php echo $case_success; ?>
                                    </div>
                                <?php endif; ?>
                                
                                <?php if (isset($case_error)): ?>
                                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                                        <?php echo $case_error; ?>
                                    </div>
                                <?php endif; ?>
                                
                                <!-- Log Support Case -->
                                <div>
                                    <h3 class="text-lg font-semibold text-navy mb-4">New Support Case</h3>
                                    <div class="bg-gray-50 p-6 rounded-lg">
                                        <form method="POST" class="space-y-4">
                                            <input type="hidden" name="action" value="log_case">
                                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                                <div>
                                                    <label class="block text-sm font-medium text-gray-700 mb-1">Category *</label>
                                                    <select name="category" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                                                        <option value="Technical">Technical Support</option>
                                                        <option value="Content">Course Content</option>
                                                        <option value="System">System Issue</option>
                                                        <option value="Upload">Upload Problem</option>
                                                        <option value="Other">Other</option>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label class="block text-sm font-medium text-gray-700 mb-1">Priority *</label>
                                                    <select name="priority" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                                                        <option value="Low">Low</option>
                                                        <option value="Medium" selected>Medium</option>
                                                        <option value="High">High</option>
                                                        <option value="Urgent">Urgent</option>
                                                    </select>
                                                </div>
                                            </div>
                                            <div>
                                                <label class="block text-sm font-medium text-gray-700 mb-1">Subject *</label>
                                                <input type="text" name="subject" placeholder="Brief description of your issue" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                                            </div>
                                            <div>
                                                <label class="block text-sm font-medium text-gray-700 mb-1">Description *</label>
                                                <textarea name="description" rows="6" placeholder="Please provide detailed information about your issue..." class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required></textarea>
                                            </div>
                                            <div class="flex space-x-3">
                                                <button type="submit" class="bg-purple text-white py-3 px-6 rounded-lg hover:bg-indigo-700 transition">
                                                    Submit Case
                                                </button>
                                                <button type="button" class="bg-gray-200 text-gray-700 py-3 px-6 rounded-lg hover:bg-gray-300 transition" onclick="document.querySelector('form').reset()">
                                                    Cancel
                                                </button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                                
                                <!-- Your Support Cases -->
                                <div>
                                    <h3 class="text-lg font-semibold text-navy mb-4">Your Support Cases</h3>
                                    <div class="bg-gray-50 p-6 rounded-lg">
                                        <?php if (empty($cases)): ?>
                                            <p class="text-gray-600 text-center py-4">No cases logged yet.</p>
                                        <?php else: ?>
                                            <div class="overflow-x-auto">
                                                <table class="w-full text-sm">
                                                    <thead class="bg-gray-200">
                                                        <tr>
                                                            <th class="px-4 py-2 text-left">Case #</th>
                                                            <th class="px-4 py-2 text-left">Subject</th>
                                                            <th class="px-4 py-2 text-left">Category</th>
                                                            <th class="px-4 py-2 text-left">Priority</th>
                                                            <th class="px-4 py-2 text-left">Status</th>
                                                            <th class="px-4 py-2 text-left">Date</th>
                                                            <th class="px-4 py-2 text-left">Action</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($cases as $case): ?>
                                                            <tr class="border-b hover:bg-gray-100 priority-<?= strtolower($case['priority']) ?>">
                                                                <td class="px-4 py-3"><strong><?= $case['case_number'] ?></strong></td>
                                                                <td class="px-4 py-3"><?= htmlspecialchars($case['subject']) ?></td>
                                                                <td class="px-4 py-3"><?= $case['category'] ?></td>
                                                                <td class="px-4 py-3">
                                                                    <span class="px-2 py-1 rounded text-white text-xs <?= 
                                                                        $case['priority'] === 'Urgent' ? 'bg-purple-600' : 
                                                                        ($case['priority'] === 'High' ? 'bg-red-600' : 
                                                                        ($case['priority'] === 'Medium' ? 'bg-yellow-600' : 'bg-green-600')) 
                                                                    ?>">
                                                                        <?= $case['priority'] ?>
                                                                    </span>
                                                                </td>
                                                                <td class="px-4 py-3">
                                                                    <span class="status-<?= strtolower(str_replace(' ', '-', $case['status'])) ?>">
                                                                        <?= $case['status'] ?>
                                                                    </span>
                                                                </td>
                                                                <td class="px-4 py-3"><?= date('M j, Y', strtotime($case['created_at'])) ?></td>
                                                                <td class="px-4 py-3">
                                                                    <a href="view_content_case.php?id=<?= $case['id'] ?>" class="bg-blue-500 text-white px-3 py-1 rounded text-sm hover:bg-blue-600 transition">
                                                                        View
                                                                    </a>
                                                                </td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
    
    <script>
        let stream = null;
        
        // Mobile sidebar toggle
        const menuButton = document.getElementById('menuButton');
        const closeSidebar = document.getElementById('closeSidebar');
        const sidebar = document.querySelector('.sidebar');
        const overlay = document.getElementById('overlay');
        
        if (menuButton && sidebar && overlay) {
            menuButton.addEventListener('click', () => {
                sidebar.classList.add('active');
                overlay.classList.add('active');
            });
            
            if (closeSidebar) {
                closeSidebar.addEventListener('click', () => {
                    sidebar.classList.remove('active');
                    overlay.classList.remove('active');
                });
            }
            
            overlay.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
        }
        
        // Settings tab switching - FIXED VERSION
        document.addEventListener('DOMContentLoaded', function() {
            const tabButtons = document.querySelectorAll('.setting-tab');
            const contentSections = document.querySelectorAll('.settings-content');
            
            // Function to switch tabs
            function switchTab(tabName) {
                console.log('Switching to tab:', tabName);
                
                // Remove active state from all buttons
                tabButtons.forEach(btn => {
                    btn.classList.remove('bg-purple', 'text-white', 'active');
                    btn.classList.add('hover:bg-gray-100', 'text-navy');
                });
                
                // Hide all content sections
                contentSections.forEach(content => {
                    content.classList.add('hidden');
                });
                
                // Find and activate the clicked button
                const activeButton = document.querySelector(`[data-tab="${tabName}"]`);
                if (activeButton) {
                    activeButton.classList.add('bg-purple', 'text-white', 'active');
                    activeButton.classList.remove('hover:bg-gray-100', 'text-navy');
                }
                
                // Show the selected content section
                const contentId = tabName + '-content';
                const activeContent = document.getElementById(contentId);
                if (activeContent) {
                    activeContent.classList.remove('hidden');
                    console.log('Showing content:', contentId);
                } else {
                    console.error('Content not found:', contentId);
                }
            }
            
            // Add click event listeners to all tab buttons
            tabButtons.forEach(button => {
                button.addEventListener('click', function() {
                    const tabName = this.getAttribute('data-tab');
                    switchTab(tabName);
                });
            });
            
            // Initialize with the appropriate tab based on PHP logic
            const defaultTab = '<?php echo $default_tab; ?>';
            switchTab(defaultTab);
            
            // Load saved photo on page load
            if (window.profilePhotoData) {
                const profilePhoto = document.getElementById('profilePhoto');
                const profileInitials = document.getElementById('profileInitials');
                
                if (profilePhoto && profileInitials) {
                    profilePhoto.src = window.profilePhotoData;
                    profilePhoto.classList.remove('hidden');
                    profileInitials.classList.add('hidden');
                }
            }
            
            // Load saved theme
            const savedTheme = localStorage.getItem('theme') || '<?php echo $theme; ?>';
            applyTheme(savedTheme);
        });
        
        // Theme functions
        function toggleTheme() {
            const currentTheme = document.documentElement.getAttribute('data-theme');
            const newTheme = currentTheme === 'light' ? 'dark' : 'light';
            applyTheme(newTheme);
        }
        
        function applyTheme(theme) {
            if (theme === 'auto') {
                const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                theme = prefersDark ? 'dark' : 'light';
            }
            document.documentElement.setAttribute('data-theme', theme);
            localStorage.setItem('theme', theme);
        }
        
        // Camera functions
        async function openCamera() {
            try {
                stream = await navigator.mediaDevices.getUserMedia({ 
                    video: { 
                        width: 300, 
                        height: 200,
                        facingMode: 'user'
                    } 
                });
                document.getElementById('cameraPreview').srcObject = stream;
                document.getElementById('cameraModal').classList.remove('hidden');
            } catch (err) {
                alert('Error accessing camera: ' + err.message);
            }
        }
        
        function closeCamera() {
            if (stream) {
                stream.getTracks().forEach(track => track.stop());
                stream = null;
            }
            document.getElementById('cameraModal').classList.add('hidden');
        }
        
        function capturePhoto() {
            const video = document.getElementById('cameraPreview');
            const canvas = document.getElementById('photoCanvas');
            const context = canvas.getContext('2d');
            
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            context.drawImage(video, 0, 0);
            
            const dataURL = canvas.toDataURL('image/png');
            
            // Update profile photo
            const profilePhoto = document.getElementById('profilePhoto');
            const profileInitials = document.getElementById('profileInitials');
            
            profilePhoto.src = dataURL;
            profilePhoto.classList.remove('hidden');
            profileInitials.classList.add('hidden');
            
            // Store in memory (not localStorage)
            window.profilePhotoData = dataURL;
            
            closeCamera();
        }
        
        function removePhoto() {
            const profilePhoto = document.getElementById('profilePhoto');
            const profileInitials = document.getElementById('profileInitials');
            
            profilePhoto.classList.add('hidden');
            profileInitials.classList.remove('hidden');
            
            delete window.profilePhotoData;
        }
        
        // Password functions
        function togglePasswordVisibility(passwordFieldId, toggleButton) {
            const passwordField = document.getElementById(passwordFieldId);
            if (passwordField.type === 'password') {
                passwordField.type = 'text';
                toggleButton.innerHTML = '<i class="fas fa-eye-slash"></i>';
            } else {
                passwordField.type = 'password';
                toggleButton.innerHTML = '<i class="fas fa-eye"></i>';
            }
        }
        
        function validatePasswordRequirements() {
            const password = document.getElementById('newPassword').value;
            
            // Check each requirement
            const hasMinLength = password.length >= 8;
            const hasLowercase = /[a-z]/.test(password);
            const hasUppercase = /[A-Z]/.test(password);
            const hasNumber = /[0-9]/.test(password);
            const hasSpecial = /[!@#$%^&*]/.test(password);
            
            // Update requirement indicators
            updateRequirement('reqLength', hasMinLength);
            updateRequirement('reqLowercase', hasLowercase);
            updateRequirement('reqUppercase', hasUppercase);
            updateRequirement('reqNumber', hasNumber);
            updateRequirement('reqSpecial', hasSpecial);
            
            // Check password match if confirm password is not empty
            if (document.getElementById('confirmPassword').value) {
                checkPasswordMatch();
            }
        }
        
        function updateRequirement(elementId, isValid) {
            const element = document.getElementById(elementId);
            if (isValid) {
                element.classList.remove('invalid');
                element.classList.add('valid');
            } else {
                element.classList.remove('valid');
                element.classList.add('invalid');
            }
        }
        
        function checkPasswordMatch() {
            const password = document.getElementById('newPassword').value;
            const confirmPassword = document.getElementById('confirmPassword').value;
            const matchElement = document.getElementById('passwordMatch');
            
            if (confirmPassword === '') {
                matchElement.innerHTML = '<i class="fas fa-circle mr-1" style="font-size: 0.5rem;"></i> Passwords must match';
                matchElement.classList.remove('valid');
                matchElement.classList.add('invalid');
                return false;
            }
            
            if (password === confirmPassword) {
                matchElement.innerHTML = '<i class="fas fa-check-circle mr-1"></i> Passwords match';
                matchElement.classList.remove('invalid');
                matchElement.classList.add('valid');
                return true;
            } else {
                matchElement.innerHTML = '<i class="fas fa-times-circle mr-1"></i> Passwords do not match';
                matchElement.classList.remove('valid');
                matchElement.classList.add('invalid');
                return false;
            }
        }
        
        function validatePasswordForm(event) {
            const password = document.getElementById('newPassword').value;
            const confirmPassword = document.getElementById('confirmPassword').value;
            
            // Check all requirements
            const hasMinLength = password.length >= 8;
            const hasLowercase = /[a-z]/.test(password);
            const hasUppercase = /[A-Z]/.test(password);
            const hasNumber = /[0-9]/.test(password);
            const hasSpecial = /[!@#$%^&*]/.test(password);
            const passwordsMatch = password === confirmPassword;
            
            if (!hasMinLength || !hasLowercase || !hasUppercase || !hasNumber || !hasSpecial || !passwordsMatch) {
                event.preventDefault();
                alert('Please ensure all password requirements are met and passwords match.');
                return false;
            }
            
            return true;
        }

        // Notification Widget JavaScript
        let currentFilter = 'all';
        let notificationCheckInterval;

        // Toggle notification dropdown
        function toggleNotifications() {
            const dropdown = document.getElementById('notificationDropdown');
            dropdown.classList.toggle('active');
            
            if (dropdown.classList.contains('active')) {
                loadNotifications();
            }
        }

        // Close dropdown when clicking outside
        document.addEventListener('click', function(event) {
            const widget = document.getElementById('notificationWidget');
            if (widget && !widget.contains(event.target)) {
                document.getElementById('notificationDropdown').classList.remove('active');
            }
        });

        // Load notifications via AJAX
        function loadNotifications() {
            fetch(`api/get_notifications.php?filter=${currentFilter}&limit=10`)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        displayNotifications(data.notifications);
                        updateNotificationBadge(data.unread_count);
                    }
                })
                .catch(error => {
                    console.error('Error loading notifications:', error);
                    document.getElementById('notificationsList').innerHTML = `
                        <div class="p-8 text-center text-red-500">
                            <i class="fas fa-exclamation-circle text-2xl mb-2"></i>
                            <p>Failed to load notifications</p>
                        </div>
                    `;
                });
        }

        // Display notifications in the list
        function displayNotifications(notifications) {
            const listElement = document.getElementById('notificationsList');
            
            if (notifications.length === 0) {
                listElement.innerHTML = `
                    <div class="p-8 text-center text-gray-500">
                        <i class="fas fa-inbox text-4xl mb-3 text-gray-400"></i>
                        <p>No notifications</p>
                    </div>
                `;
                return;
            }
            
            listElement.innerHTML = notifications.map(notification => {
                const icon = getNotificationIcon(notification.type);
                const timeAgo = formatTimeAgo(notification.created_at);
                const unreadClass = notification.is_read ? '' : 'unread';
                
                return `
                    <div class="notification-item ${unreadClass}" onclick="handleNotificationClick(${notification.notification_id}, ${notification.is_read})">
                        <div class="flex items-start space-x-3">
                            <div class="notification-icon ${icon.bgColor}">
                                <i class="fas ${icon.icon} ${icon.textColor}"></i>
                            </div>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm ${notification.is_read ? 'text-gray-600' : 'text-navy font-semibold'}">
                                    ${escapeHtml(notification.message)}
                                </p>
                                <p class="text-xs text-gray-500 mt-1">
                                    <i class="far fa-clock mr-1"></i>${timeAgo}
                                </p>
                            </div>
                            ${!notification.is_read ? '<div class="flex-shrink-0"><div class="w-2 h-2 bg-gold rounded-full"></div></div>' : ''}
                        </div>
                    </div>
                `;
            }).join('');
        }

        // Get icon based on notification type
        function getNotificationIcon(type) {
            const icons = {
                content_upload: { icon: 'fa-upload', bgColor: 'bg-blue-100', textColor: 'text-blue-600' },
                content_update: { icon: 'fa-sync', bgColor: 'bg-green-100', textColor: 'text-green-600' },
                content_edit: { icon: 'fa-edit', bgColor: 'bg-yellow-100', textColor: 'text-yellow-600' },
                content_delete: { icon: 'fa-trash', bgColor: 'bg-red-100', textColor: 'text-red-600' },
                upload: { icon: 'fa-upload', bgColor: 'bg-blue-100', textColor: 'text-blue-600' },
                edit: { icon: 'fa-edit', bgColor: 'bg-yellow-100', textColor: 'text-yellow-600' },
                delete: { icon: 'fa-trash', bgColor: 'bg-red-100', textColor: 'text-red-600' },
                add: { icon: 'fa-plus-circle', bgColor: 'bg-green-100', textColor: 'text-green-600' },
                approval: { icon: 'fa-check-circle', bgColor: 'bg-green-100', textColor: 'text-green-600' },
                student_activity: { icon: 'fa-users', bgColor: 'bg-indigo-100', textColor: 'text-indigo-600' }
            };
            return icons[type] || { icon: 'fa-bell', bgColor: 'bg-gray-100', textColor: 'text-gray-600' };
        }

        // Format timestamp to relative time
        function formatTimeAgo(timestamp) {
            const now = new Date();
            const time = new Date(timestamp);
            const diff = Math.floor((now - time) / 1000);
            
            if (diff < 60) return 'Just now';
            if (diff < 3600) return `${Math.floor(diff / 60)} min ago`;
            if (diff < 86400) return `${Math.floor(diff / 3600)} hours ago`;
            if (diff < 604800) return `${Math.floor(diff / 86400)} days ago`;
            
            return time.toLocaleDateString();
        }

        // Escape HTML to prevent XSS
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        // Handle notification click
        function handleNotificationClick(notificationId, isRead) {
            if (!isRead) {
                markAsRead(notificationId);
            }
        }

        // Mark single notification as read
        function markAsRead(notificationId) {
            fetch('api/mark_notification_read.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ notification_id: notificationId })
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    loadNotifications();
                    updateNotificationCount();
                }
            })
            .catch(error => console.error('Error:', error));
        }

        // Mark all as read
        function markAllAsRead() {
            fetch('api/mark_all_notifications_read.php', {
                method: 'POST'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    loadNotifications();
                    updateNotificationCount();
                }
            })
            .catch(error => console.error('Error:', error));
        }

        // Filter notifications
        function filterNotifications(filter) {
            currentFilter = filter;
            
            document.querySelectorAll('.filter-tab').forEach(tab => {
                tab.classList.remove('active');
                if (tab.dataset.filter === filter) {
                    tab.classList.add('active');
                }
            });
            
            loadNotifications();
        }

        // Update notification badge
        function updateNotificationBadge(count) {
            const badge = document.getElementById('notificationBadge');
            if (badge) {
                if (count > 0) {
                    badge.textContent = count > 99 ? '99+' : count;
                    badge.style.display = 'block';
                } else {
                    badge.style.display = 'none';
                }
            }
        }

        // Update notification count
        function updateNotificationCount() {
            fetch('api/get_notification_count.php')
                .then(response => response.json())
                .then(data => {
                    updateNotificationBadge(data.count);
                })
                .catch(error => console.error('Error:', error));
        }

        // Auto-refresh notification count every 30 seconds
        function startNotificationChecking() {
            updateNotificationCount();
            notificationCheckInterval = setInterval(updateNotificationCount, 30000);
        }

        // Stop checking
        function stopNotificationChecking() {
            if (notificationCheckInterval) {
                clearInterval(notificationCheckInterval);
            }
        }

        // Start checking when page loads
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', startNotificationChecking);
        } else {
            startNotificationChecking();
        }

        // Stop checking when page unloads
        window.addEventListener('beforeunload', stopNotificationChecking);
        
    </script>
</body>
</html>