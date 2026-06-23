<?php

session_start();

include(__DIR__ . "/includes/db.php");

include(__DIR__ . "/includes/functions.php");

// Check if user is logged in and has 'student' role
check_session();

if ($_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}

// Fetch user details
$user_id = $_SESSION['user_id'];
try {
    $stmt = $pdo->prepare("SELECT first_name, email, package_selected, subjects FROM students WHERE id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        session_destroy();
        header("Location: login.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching student: " . $e->getMessage());
    session_destroy();
    header("Location: login.php");
    exit;
}

// Get user's initials for avatar
$username = htmlspecialchars($user['first_name']);
$initials = strtoupper(substr($username, 0, 2));

// Fetch enrolled courses for sidebar
$courses = [];
try {
    $stmt = $pdo->prepare("SELECT course_id, course_name FROM enrollments WHERE user_id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching enrollments: " . $e->getMessage());
}

// Define package features
$package_features = [
    'Basic' => [
        'subjects' => 1,
        'features' => ['courses', 'past_papers'],
        'price' => 0
    ],
    'Standard' => [
        'subjects' => 2,
        'features' => ['courses', 'past_papers', 'live_lessons', 'progress_tracking'],
        'price' => 699
    ],
    'Premium' => [
        'subjects' => 4,
        'features' => ['courses', 'past_papers', 'live_lessons', 'progress_tracking', 'mock_exams', 'social_forums'],
        'price' => 1199
 ]
];

$package = $user['package_selected'] ?? 'Basic';
$features = $package_features[$package]['features'] ?? ['courses', 'past_papers'];
$current_subjects = json_decode($user['subjects'] ?? '[]', true);
$subject_count = count($current_subjects);

// Check subscription status
$subscription_status = 'active';
$days_remaining = 0;
$days_expired = 0;

try {
    $stmt = $pdo->prepare("SELECT subscription_start_date, subscription_end_date, subscription_status, cancellation_requested_at FROM students WHERE id = ?");
    $stmt->execute([$user_id]);
    $student_data = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($student_data) {
        $current_date = date('Y-m-d');
        $end_date = $student_data['subscription_end_date'];
        
        // If no end date set (legacy accounts), set one
        if (!$end_date) {
            $end_date = date('Y-m-d', strtotime('+30 days'));
            $stmt = $pdo->prepare("UPDATE students SET subscription_start_date = CURDATE(), subscription_end_date = ? WHERE id = ?");
            $stmt->execute([$end_date, $user_id]);
        }
        
        // Check if subscription has ended
        if ($current_date > $end_date) {
            $subscription_status = 'expired';
            $stmt = $pdo->prepare("SELECT DATEDIFF(CURDATE(), subscription_end_date) as days_expired FROM students WHERE id = ?");
            $stmt->execute([$user_id]);
            $expiry_data = $stmt->fetch(PDO::FETCH_ASSOC);
            $days_expired = $expiry_data['days_expired'] ?? 0;
        } elseif ($student_data['subscription_status'] === 'cancelled' && $current_date <= $end_date) {
            $subscription_status = 'cancelled_active';
            $stmt = $pdo->prepare("SELECT DATEDIFF(subscription_end_date, CURDATE()) as days_remaining FROM students WHERE id = ?");
            $stmt->execute([$user_id]);
            $remaining_data = $stmt->fetch(PDO::FETCH_ASSOC);
            $days_remaining = $remaining_data['days_remaining'] ?? 0;
        } else {
            $stmt = $pdo->prepare("SELECT DATEDIFF(subscription_end_date, CURDATE()) as days_remaining FROM students WHERE id = ?");
            $stmt->execute([$user_id]);
            $remaining_data = $stmt->fetch(PDO::FETCH_ASSOC);
            $days_remaining = $remaining_data['days_remaining'] ?? 0;
        }
    }
} catch (PDOException $e) {
    error_log("Error checking subscription: " . $e->getMessage());
}

// Handle profile update
$errors = [];
$success = '';

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_profile'])) {
    $new_first_name = trim($_POST['first_name'] ?? '');
    $new_email = trim($_POST['email'] ?? '');
    $new_password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    // Validate inputs
    if (empty($new_first_name)) {
        $errors[] = "First name is required.";
    } elseif (strlen($new_first_name) < 2) {
        $errors[] = "First name must be at least 2 characters long.";
    }

    if (empty($new_email)) {
        $errors[] = "Email is required.";
    } elseif (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Invalid email format.";
    } else {
        $stmt = $pdo->prepare("SELECT id FROM students WHERE email = :email AND id != :user_id");
        $stmt->execute(['email' => $new_email, 'user_id' => $user_id]);
        if ($stmt->fetch()) {
            $errors[] = "This email is already in use.";
        }
    }

    if (!empty($new_password)) {
        if (strlen($new_password) < 6) {
            $errors[] = "Password must be at least 6 characters long.";
        } elseif ($new_password !== $confirm_password) {
            $errors[] = "Passwords do not match.";
        }
    }

    if (empty($errors)) {
        try {
            $update_sql = "UPDATE students SET first_name = :first_name, email = :email";
            $params = [':first_name' => $new_first_name, ':email' => $new_email, ':id' => $user_id];

            if (!empty($new_password)) {
                $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                $update_sql .= ", password = :password";
                $params['password'] = $hashed_password;
            }

            $update_sql .= " WHERE id = :id";
            $stmt = $pdo->prepare($update_sql);
            $stmt->execute($params);

            $success = "Profile updated successfully!";
            $username = htmlspecialchars($new_first_name);
            $initials = strtoupper(substr($username, 0, 2));
            $user['first_name'] = $new_first_name;
            $user['email'] = $new_email;

        } catch (PDOException $e) {
            error_log("Error updating profile: " . $e->getMessage());
            $errors[] = "An error occurred while updating profile. Please try again.";
        }
    }
}

// Handle package update
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_package'])) {
    $new_package = trim($_POST['new_package'] ?? '');
    $action = $_POST['package_action'] ?? '';
    $selected_subjects = $_POST['selected_subjects'] ?? $current_subjects;
    $confirm_cancel = $_POST['confirm_cancel'] ?? '';

    $package_order = ['Basic' => 1, 'Standard' => 2, 'Premium' => 3];

    if (!array_key_exists($new_package, $package_features) && $action !== 'cancel') {
        $errors[] = "Invalid package selected.";
    } else {
        try {
            if ($action === 'upgrade') {
                if ($package_order[$new_package] <= $package_order[$package]) {
                    $errors[] = "Please select a higher-tier package for upgrade.";
                } else {
                    // Redirect to enroll.php for upgrade with all necessary parameters
                    $_SESSION['upgrade_data'] = [
                        'user_id' => $user_id,
                        'current_package' => $package,
                        'new_package' => $new_package,
                        'current_subjects' => $current_subjects,
                        'action' => 'upgrade'
                    ];
                    header("Location: enroll.php?action=upgrade&from=" . urlencode($package) . "&to=" . urlencode($new_package));
                    exit;
                }
            } elseif ($action === 'downgrade') {
                if ($package_order[$new_package] >= $package_order[$package]) {
                    $errors[] = "Please select a lower-tier package for downgrade.";
                } else {
                    $max_subjects = $package_features[$new_package]['subjects'];
                    if (count($selected_subjects) > $max_subjects) {
                        $errors[] = "You can select only up to $max_subjects subjects for $new_package.";
                    } else {
                        // Update subjects and enrollments
                        $subjects_json = json_encode($selected_subjects);
                        $stmt = $pdo->prepare("UPDATE students SET package_selected = :package, subjects = :subjects WHERE id = :user_id");
                        $stmt->execute([':package' => $new_package, ':subjects' => $subjects_json, ':user_id' => $user_id]);

                        $_SESSION['package_selected'] = $new_package;

                        // Update enrollments
                        $stmt = $pdo->prepare("DELETE FROM enrollments WHERE user_id = :user_id");
                        $stmt->execute([':user_id' => $user_id]);

                        foreach ($selected_subjects as $subject) {
                            $stmt = $pdo->prepare("SELECT id FROM courses WHERE course_name = :course_name");
                            $stmt->execute([':course_name' => $subject]);
                            $course = $stmt->fetch(PDO::FETCH_ASSOC);
                            if ($course) {
                                $stmt = $pdo->prepare("INSERT INTO enrollments (user_id, course_id, course_name, progress, lessons_remaining) VALUES (:user_id, :course_id, :course_name, 0, 0)");
                                $stmt->execute([
                                    ':user_id' => $user_id,
                                    ':course_id' => $course['id'],
                                    ':course_name' => $subject
                                ]);
                            }
                        }

                        // Log payment
                        $transaction_id = 'TXN-' . time() . '-' . $user_id;
                        $stmt = $pdo->prepare("INSERT INTO payments (student_id, package, amount, payment_method, status, transaction_id, created_at) VALUES (:student_id, :package, :amount, 'system', 'completed', :transaction_id, NOW())");
                        $stmt->execute([
                            ':student_id' => $user_id,
                            ':package' => $new_package,
                            ':amount' => $package_features[$new_package]['price'],
                            ':transaction_id' => $transaction_id
                        ]);

                        // Add notification
                        $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, created_at) VALUES (:user_id, 'general', :message, NOW())");
                        $stmt->execute([
                            ':user_id' => $user_id,
                            ':message' => "Your package has been downgraded to $new_package."
                        ]);

                        $success = "Package downgraded to $new_package successfully!";
                        $package = $new_package;
                        $current_subjects = $selected_subjects;
                        $subject_count = count($current_subjects);
                        $features = $package_features[$new_package]['features'];
                    }
                }
            } elseif ($action === 'cancel') {
                // Instead of immediate deletion, set cancellation flag and let subscription run until end date
                $cancellation_date = date('Y-m-d H:i:s');
                
                $stmt = $pdo->prepare("UPDATE students SET cancellation_requested_at = :cancellation_date, subscription_status = 'cancelled' WHERE id = :user_id");
                $stmt->execute([':cancellation_date' => $cancellation_date, ':user_id' => $user_id]);
                
                // Add notification
                $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, created_at) VALUES (:user_id, 'general', :message, NOW())");
                $stmt->execute([
                    ':user_id' => $user_id,
                    ':message' => "Your package cancellation is scheduled. You can access content until your subscription end date."
                ]);
                
                $success = "Package cancellation scheduled. You can access content until your subscription end date.";
            }
        } catch (PDOException $e) {
            error_log("Error updating package: " . $e->getMessage());
            $errors[] = "An error occurred while updating package. Please try again.";
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <style>
        :root {
            --navy: #1e3a6c;
            --gold: #fbbf24;
            --beige: #f5f5dc;
        }
        body { font-family: 'Poppins', sans-serif; }
        .bg-navy { background-color: var(--navy); }
        .bg-gold { background-color: var(--gold); }
        .bg-beige { background-color: var(--beige); }
        .text-navy { color: var(--navy); }
        .text-gold { color: var(--gold); }
        .border-gold { border-color: var(--gold); }
        .dashboard-card { transition: transform 0.3s ease, box-shadow 0.3s ease; }
        .dashboard-card:hover { transform: translateY(-5px); box-shadow: 0 10px 20px rgba(0, 0, 0, 0.1); }
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .notification-dot { position: absolute; top: -5px; right: -5px; width: 12px; height: 12px; background-color: #ef4444; border-radius: 50%; }
    </style>
</head>
<body class="bg-beige">

    <!-- Overlay for mobile sidebar -->
    <div class="overlay" id="overlay"></div>

    <!-- Sidebar Navigation -->
    <div class="sidebar bg-navy text-white w-64 fixed h-screen overflow-y-auto" id="sidebar">
        <div class="p-6">
            <div class="flex items-center justify-between mb-10">
                <div class="flex items-center">
                    <img src="Images/ChatGPT Image Sep 15, 2025, 08_43_22 PM.png" alt="NovaTech Logo" class="h-10 w-auto"/>
                    <span class="ml-3 text-xl font-bold">NovaTech FET <span class="text-gold">College</span></span>
                </div>
                <button class="text-white md:hidden" id="closeSidebar"><i class="fas fa-times"></i></button>
            </div>

            <div class="mb-8 p-4 bg-white bg-opacity-10 rounded-lg">
                <div class="flex items-center">
                    <div class="w-12 h-12 bg-gold rounded-full flex items-center justify-center mr-3">
                        <span class="text-navy font-bold"><?php echo $initials; ?></span>
                    </div>
                    <div>
                        <h3 class="font-semibold"><?php echo $username; ?></h3>
                        <p class="text-gold text-sm"><?php echo !empty($courses) ? implode(', ', array_column($courses, 'course_name')) : 'No courses enrolled'; ?></p>
                    </div>
                </div>
            </div>

            <nav class="space-y-2">
                <a href="student-dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'student-dashboard.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-home mr-3"></i><span>Dashboard</span>
                </a>

                <?php if (in_array('courses', $features)): ?>
                <a href="my-courses.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'my-courses.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-book-open mr-3"></i><span>My Subjects</span>
                </a>
                <?php endif; ?>

                <?php if (in_array('past_papers', $features)): ?>
                <a href="past-papers.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'past-papers.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-file-alt mr-3"></i><span>Past Papers</span>
                </a>
                <?php endif; ?>

                <?php if (in_array('live_lessons', $features)): ?>
                <a href="live-lessons.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'live-lessons.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-video mr-3"></i><span>Live Lessons</span>
                </a>
                <?php endif; ?>

                <?php if (in_array('progress_tracking', $features)): ?>
                <a href="progress-tracking.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'progress-tracking.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-chart-line mr-3"></i><span>Progress Tracking</span>
                </a>
                <?php endif; ?>

                <?php if (in_array('social_forums', $features)): ?>
                <a href="study-groups.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'study-groups.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-users mr-3"></i><span>Social Chatroom</span>
                </a>
				<a href="student-messages.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'student-messages.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                </a>
                <?php endif; ?>

                <a href="schedule.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'schedule.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-calendar-alt mr-3"></i><span>Timetable</span>
                </a>

                <a href="log_case.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'log_case.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-life-ring mr-3"></i><span>Log Cases</span>
                </a>

                <a href="settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'settings.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-cog mr-3"></i><span>My Profile</span>
                </a>

                <a href="logout.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'logout.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-sign-out-alt mr-3"></i><span>Logout</span>
                </a>
            </nav>
        </div>
    </div>

    <!-- Main Content -->
    <div class="md:ml-64">

        <!-- Top Navigation -->
        <header class="bg-white shadow-md">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars text-xl"></i></button>
                    <h1 class="text-xl font-bold text-navy">My Profile</h1>
                    <div class="flex items-center space-x-4">
                        <div class="relative">
                            <button id="notificationButton" class="text-navy relative">
                                <i class="fas fa-bell text-xl"></i>
                                <span id="notificationDot" class="notification-dot hidden"></span>
                            </button>
                            <div id="notificationDropdown" class="hidden absolute right-0 mt-2 w-80 bg-white rounded-lg shadow-lg z-50 max-h-96 overflow-y-auto">
                                <div class="p-4 border-b">
                                    <h3 class="text-lg font-semibold text-navy">Notifications</h3>
                                </div>
                                <div id="notificationList" class="divide-y"></div>
                                <div class="p-4 border-t text-center">
                                    <a href="notifications.php" class="text-gold hover:underline text-sm">View All Notifications</a>
                                </div>
                            </div>
                        </div>
                        <div class="hidden md:flex items-center">
                            <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                            </div>
                            <span class="text-navy font-medium"><?php echo $username; ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Settings Content -->
        <main class="container mx-auto px-6 py-8">
            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                <h2 class="text-xl font-bold text-navy mb-6">My Profile</h2>

                <?php if (!empty($errors)): ?>
                <div class="mb-4 p-4 bg-red-100 text-red-600 rounded-lg">
                    <?php foreach ($errors as $error): ?>
                    <p><?php echo htmlspecialchars($error); ?></p>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <?php if ($success): ?>
                <div class="mb-4 p-4 bg-green-100 text-green-600 rounded-lg">
                    <p><?php echo htmlspecialchars($success); ?></p>
                </div>
                <?php endif; ?>

                <!-- Subscription Status -->
                <div class="mb-8">
                    <h3 class="text-lg font-semibold text-navy mb-4">Subscription Status</h3>
                    <div class="p-4 border border-gray-200 rounded-lg">
                        <p class="text-gray-600"><strong>Status:</strong> 
                            <?php 
                            if ($subscription_status === 'active') {
                                echo '<span class="text-green-600">Active</span>';
                            } elseif ($subscription_status === 'cancelled_active') {
                                echo '<span class="text-yellow-600">Cancelled (Active until end date)</span>';
                            } else {
                                echo '<span class="text-red-600">Expired</span>';
                            }
                            ?>
                        </p>
                        <p class="text-gray-600"><strong>Days Remaining:</strong> 
                            <?php 
                            if ($subscription_status === 'expired') {
                                echo '<span class="text-red-600">Expired ' . $days_expired . ' days ago</span>';
                            } else {
                                echo $days_remaining . ' days';
                            }
                            ?>
                        </p>
                        
                        <?php if ($subscription_status === 'expired'): ?>
                        <div class="mt-4 p-3 bg-red-100 border border-red-300 rounded">
                            <p class="text-red-700 font-semibold">Your subscription has expired. Please renew to access content.</p>
                            <button onclick="renewPackage('<?php echo $package; ?>')" class="mt-2 bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition">
                                Renew <?php echo $package; ?> Package
                            </button>
                        </div>
                        <?php elseif ($days_remaining <= 2 && $subscription_status !== 'cancelled_active'): ?>
                        <div class="mt-4 p-3 bg-yellow-100 border border-yellow-300 rounded">
                            <p class="text-yellow-700 font-semibold">Your subscription expires in <?php echo $days_remaining; ?> days. Please renew to avoid interruption.</p>
                            <button onclick="renewPackage('<?php echo $package; ?>')" class="mt-2 bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition">
                                Renew Now
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Package Details -->
                <div class="mb-8">
                    <h3 class="text-lg font-semibold text-navy mb-4">Current Package Details</h3>
                    <div class="p-4 border border-gray-200 rounded-lg">
                        <p class="text-gray-600"><strong>Package:</strong> <?php echo htmlspecialchars($package ?: 'None'); ?></p>
                        <p class="text-gray-600"><strong>Subjects Allowed:</strong> <?php echo $package ? $package_features[$package]['subjects'] : '0'; ?></p>
                        <p class="text-gray-600"><strong>Current Subjects:</strong> <?php echo $subject_count ? implode(', ', $current_subjects) : 'None'; ?></p>
                        <p class="text-gray-600"><strong>Features:</strong> <?php echo $package ? implode(', ', $features) : 'None'; ?></p>
                        <p class="text-gray-600"><strong>Price:</strong> R<?php echo $package ? $package_features[$package]['price'] : '0'; ?>/month</p>
                    </div>
                </div>

                <!-- Profile Update Form -->
                <div class="mb-8">
                    <h3 class="text-lg font-semibold text-navy mb-4">Update Profile</h3>
                    <form method="POST" class="space-y-4">
                        <input type="hidden" name="update_profile" value="1">
                        <div>
                            <label for="first_name" class="block text-sm font-medium text-navy">First Name</label>
                            <input type="text" id="first_name" name="first_name" value="<?php echo htmlspecialchars($user['first_name']); ?>" class="w-full p-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-gold">
                        </div>
                        <div>
                            <label for="email" class="block text-sm font-medium text-navy">Email</label>
                            <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($user['email']); ?>" class="w-full p-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-gold">
                        </div>
                        <div>
                            <label for="password" class="block text-sm font-medium text-navy">New Password (leave blank to keep current)</label>
                            <input type="password" id="password" name="password" class="w-full p-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-gold">
                        </div>
                        <div>
                            <label for="confirm_password" class="block text-sm font-medium text-navy">Confirm New Password</label>
                            <input type="password" id="confirm_password" name="confirm_password" class="w-full p-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-gold">
                        </div>
                        <button type="submit" class="bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition">Save Profile Changes</button>
                    </form>
                </div>

                <!-- Package Update Form -->
                <div>
                    <h3 class="text-lg font-semibold text-navy mb-4">Manage Package</h3>
                    <form method="POST" class="space-y-4" id="packageForm">
                        <input type="hidden" name="update_package" value="1">
                        <input type="hidden" name="confirm_cancel" id="confirm_cancel" value="">

                        <div>
                            <label for="new_package" class="block text-sm font-medium text-navy">Select New Package</label>
                            <select id="new_package" name="new_package" class="w-full p-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-gold">
                                <option value="">Select a package</option>
                                <?php foreach ($package_features as $pkg => $details): ?>
                                <?php if ($pkg !== $package): ?>
                                <option value="<?php echo $pkg; ?>"><?php echo $pkg; ?> (<?php echo $details['subjects']; ?> subjects, R<?php echo $details['price']; ?>/month)</option>
                                <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div id="subject_selection" class="hidden">
                            <label class="block text-sm font-medium text-navy mb-2">Select Subjects to Keep</label>
                            <?php foreach ($current_subjects as $subject): ?>
                            <div class="flex items-center mb-2">
                                <input type="checkbox" name="selected_subjects[]" value="<?php echo htmlspecialchars($subject); ?>" checked class="mr-2">
                                <span class="text-gray-600"><?php echo htmlspecialchars($subject); ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="flex space-x-4">
                            <?php if ($package !== 'Premium'): ?>
                            <button type="submit" name="package_action" value="upgrade" class="bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition">Upgrade Package</button>
                            <?php endif; ?>

                            <?php if ($package !== 'Basic' && $package): ?>
                            <button type="submit" name="package_action" value="downgrade" class="bg-gray-500 text-white py-2 px-4 rounded-lg hover:bg-gray-600 transition">Downgrade Package</button>
                            <?php endif; ?>

                            <?php if ($package && $package !== 'Basic' && $subscription_status !== 'cancelled_active'): ?>
                            <button type="button" onclick="renewPackage('<?php echo $package; ?>')" class="bg-green-500 text-white py-2 px-4 rounded-lg hover:bg-green-600 transition">
                                Renew Package
                            </button>
                            <?php endif; ?>

                            <?php if ($package): ?>
                            <button type="button" name="package_action" value="cancel" onclick="confirmCancel()" class="bg-red-500 text-white py-2 px-4 rounded-lg hover:bg-red-600 transition">Cancel Package</button>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>
        </main>
    </div>

    <script>
        // Mobile sidebar toggle
        const menuButton = document.getElementById('menuButton');
        const closeSidebar = document.getElementById('closeSidebar');
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('overlay');

        menuButton.addEventListener('click', () => {
            sidebar.classList.add('active');
            overlay.classList.add('active');
        });

        closeSidebar.addEventListener('click', () => {
            sidebar.classList.remove('active');
            overlay.classList.remove('active');
        });

        overlay.addEventListener('click', () => {
            sidebar.classList.remove('active');
            overlay.classList.remove('active');
        });

        // Notification handling
        const notificationButton = document.getElementById('notificationButton');
        const notificationDropdown = document.getElementById('notificationDropdown');
        const notificationList = document.getElementById('notificationList');
        const notificationDot = document.getElementById('notificationDot');

        notificationButton.addEventListener('click', () => {
            notificationDropdown.classList.toggle('hidden');
            if (!notificationDropdown.classList.contains('hidden')) {
                markNotificationsAsRead();
            }
        });

        function fetchNotifications() {
            fetch('notifications_api.php')
            .then(response => response.json())
            .then(data => {
                if (data.error) {
                    console.error('Error fetching notifications:', data.error);
                    return;
                }

                notificationList.innerHTML = '';
                let unreadCount = 0;

                if (data.length === 0) {
                    notificationList.innerHTML = '<p class="p-4 text-sm text-gray-600">No notifications</p>';
                } else {
                    data.forEach(notification => {
                        if (!notification.is_read) unreadCount++;

                        const notificationItem = document.createElement('div');
                        notificationItem.className = 'p-4 hover:bg-gray-50 cursor-pointer';
                        notificationItem.innerHTML = `
                            <div class="flex items-start">
                                <i class="fas fa-${getNotificationIcon(notification.type)} text-${getNotificationColor(notification.type)} mr-3 mt-1"></i>
                                <div>
                                    <p class="text-sm text-gray-800">${notification.message}</p>
                                    <p class="text-xs text-gray-500">${new Date(notification.created_at).toLocaleString('en-ZA', { timeZone: 'Africa/Johannesburg' })}</p>
                                </div>
                            </div>
                        `;
                        notificationList.appendChild(notificationItem);
                    });
                }

                notificationDot.classList.toggle('hidden', unreadCount === 0);
            })
            .catch(error => {
                console.error('Error fetching notifications:', error);
            });
        }

        function getNotificationIcon(type) {
            const icons = {
                general: 'bell',
                assignment: 'file-alt',
                live_lesson: 'video',
                exam: 'clipboard-check',
                study_group: 'users'
            };
            return icons[type] || 'bell';
        }

        function getNotificationColor(type) {
            const colors = {
                general: 'gray-600',
                assignment: 'blue-600',
                live_lesson: 'green-600',
                exam: 'purple-600',
                study_group: 'yellow-600'
            };
            return colors[type] || 'gray-600';
        }

        function markNotificationsAsRead() {
            fetch('mark_notifications_read.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' }
            })
            .then(() => {
                notificationDot.classList.add('hidden');
            })
            .catch(error => {
                console.error('Error marking notifications as read:', error);
            });
        }

        // Show subject selection for downgrade
        const newPackageSelect = document.getElementById('new_package');
        const subjectSelectionDiv = document.getElementById('subject_selection');

        if (newPackageSelect && subjectSelectionDiv) {
            newPackageSelect.addEventListener('change', () => {
                const selectedPackage = newPackageSelect.value;
                const maxSubjects = {
                    'Basic': 1,
                    'Standard': 2,
                    'Premium': 4
                }[selectedPackage] || Infinity;
                const currentSubjectCount = <?php echo $subject_count; ?>;

                subjectSelectionDiv.classList.toggle('hidden', !(selectedPackage && currentSubjectCount > maxSubjects));
            });
        }

        // Package cancellation confirmation
        function confirmCancel() {
            if (confirm('Are you 100% sure you want to cancel your package? Your subscription will remain active until the end of your current billing period.')) {
                document.getElementById('confirm_cancel').value = 'yes';
                // Create hidden inputs for the form submission
                const form = document.getElementById('packageForm');
                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'package_action';
                actionInput.value = 'cancel';
                form.appendChild(actionInput);

                const updateInput = document.createElement('input');
                updateInput.type = 'hidden';
                updateInput.name = 'update_package';
                updateInput.value = '1';
                form.appendChild(updateInput);

                form.submit();
            }
        }

        // Package renewal function
        function renewPackage(currentPackage) {
            if (confirm('Are you sure you want to renew your ' + currentPackage + ' package for another 30 days?')) {
                // Redirect to enroll.php for renewal (same as upgrade flow)
                window.location.href = 'enroll.php?action=renew&package=' + encodeURIComponent(currentPackage);
            }
        }

        fetchNotifications();
        setInterval(fetchNotifications, 30000);
    </script>
</body>
</html>