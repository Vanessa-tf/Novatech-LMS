<?php
session_start();

include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Check if user is logged in and has 'parent' role
check_session();

if ($_SESSION['role'] !== 'parent') {
    header("Location: login.php");
    exit;
}

$parent_id = $_SESSION['user_id'];

// Fetch parent details and linked children
try {
    $stmt = $pdo->prepare("
        SELECT f.*, s.financier_name, s.financier_relationship, 
               s.id as student_id, s.first_name, s.surname, s.email, 
               s.package_selected, s.subjects, s.subscription_start_date, 
               s.subscription_end_date, s.subscription_status, s.cancellation_requested_at
        FROM financiers f 
        INNER JOIN students s ON f.student_id = s.id 
        WHERE f.id = :parent_id
    ");
    $stmt->execute(['parent_id' => $parent_id]);
    $parent_data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$parent_data) {
        session_destroy();
        header("Location: login.php");
        exit;
    }

    // For now, use first child (you can extend to handle multiple children later)
    $parent = $parent_data[0];
    $child = [
        'id' => $parent['student_id'],
        'first_name' => $parent['first_name'],
        'surname' => $parent['surname'],
        'email' => $parent['email'],
        'package_selected' => $parent['package_selected'],
        'subjects' => $parent['subjects'],
        'subscription_start_date' => $parent['subscription_start_date'],
        'subscription_end_date' => $parent['subscription_end_date'],
        'subscription_status' => $parent['subscription_status'],
        'cancellation_requested_at' => $parent['cancellation_requested_at']
    ];

    // Get parent's full name
    $parent_name = !empty($parent['financier_name']) ? $parent['financier_name'] : 'Parent';
    $initials = '';
    if (!empty($parent_name)) {
        $name_parts = explode(' ', $parent_name);
        $initials = strtoupper(substr($name_parts[0], 0, 1) . (isset($name_parts[1]) ? substr($name_parts[1], 0, 1) : substr($name_parts[0], 1, 1)));
    } else {
        $initials = 'P';
    }

    // Get child's full name
    $child_name = htmlspecialchars($child['first_name'] . ' ' . $child['surname']);

} catch (PDOException $e) {
    error_log("Error fetching parent/child data: " . $e->getMessage());
    $errors[] = "Unable to load package information. Please try again later.";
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

$package = $child['package_selected'] ?? 'Basic';
$features = $package_features[$package]['features'] ?? ['courses', 'past_papers'];
$current_subjects = json_decode($child['subjects'] ?? '[]', true);
$subject_count = count($current_subjects);

// Check subscription status
$subscription_status = 'active';
$days_remaining = 0;
$days_expired = 0;

try {
    $current_date = date('Y-m-d');
    $end_date = $child['subscription_end_date'];
    
    // If no end date set (legacy accounts), set one
    if (!$end_date && $package !== 'Basic') {
        $end_date = date('Y-m-d', strtotime('+30 days'));
        $stmt = $pdo->prepare("UPDATE students SET subscription_start_date = CURDATE(), subscription_end_date = ? WHERE id = ?");
        $stmt->execute([$end_date, $child['id']]);
        $child['subscription_end_date'] = $end_date;
    }
    
    // Check if subscription has ended
    if ($end_date && $current_date > $end_date) {
        $subscription_status = 'expired';
        $stmt = $pdo->prepare("SELECT DATEDIFF(CURDATE(), subscription_end_date) as days_expired FROM students WHERE id = ?");
        $stmt->execute([$child['id']]);
        $expiry_data = $stmt->fetch(PDO::FETCH_ASSOC);
        $days_expired = $expiry_data['days_expired'] ?? 0;
    } elseif ($child['subscription_status'] === 'cancelled' && $current_date <= $end_date) {
        $subscription_status = 'cancelled';
        $stmt = $pdo->prepare("SELECT DATEDIFF(subscription_end_date, CURDATE()) as days_remaining FROM students WHERE id = ?");
        $stmt->execute([$child['id']]);
        $remaining_data = $stmt->fetch(PDO::FETCH_ASSOC);
        $days_remaining = $remaining_data['days_remaining'] ?? 0;
    } elseif ($end_date) {
        $stmt = $pdo->prepare("SELECT DATEDIFF(subscription_end_date, CURDATE()) as days_remaining FROM students WHERE id = ?");
        $stmt->execute([$child['id']]);
        $remaining_data = $stmt->fetch(PDO::FETCH_ASSOC);
        $days_remaining = $remaining_data['days_remaining'] ?? 0;
    }
} catch (PDOException $e) {
    error_log("Error checking subscription: " . $e->getMessage());
}

// Handle package update
$errors = [];
$success = '';

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_package'])) {
    $new_package = trim($_POST['new_package'] ?? '');
    $action = $_POST['package_action'] ?? '';
    $selected_subjects = $_POST['selected_subjects'] ?? $current_subjects;
    $confirm_cancel = $_POST['confirm_cancel'] ?? '';
    
    $package_order = ['Basic' => 1, 'Standard' => 2, 'Premium' => 3];
    
    if (!array_key_exists($new_package, $package_features) && $action !== 'cancel' && $action !== 'renew') {
        $errors[] = "Invalid package selected.";
    } else {
        try {
            if ($action === 'upgrade') {
                if ($package_order[$new_package] <= $package_order[$package]) {
                    $errors[] = "Please select a higher-tier package for upgrade.";
                } else {
                    // FIXED: Store child's user_id in session so enroll.php can use it
                    $_SESSION['upgrade_data'] = [
                        'user_id' => $child['id'], // This is the STUDENT'S ID
                        'current_package' => $package,
                        'new_package' => $new_package,
                        'current_subjects' => $current_subjects,
                        'action' => 'upgrade',
                        'is_parent_upgrade' => true,
                        'parent_id' => $parent_id
                    ];
                    
                    // FIXED: Temporarily switch session to student for enroll.php
                    $_SESSION['temp_student_id'] = $child['id'];
                    $_SESSION['temp_original_role'] = $_SESSION['role'];
                    $_SESSION['temp_original_user_id'] = $_SESSION['user_id'];
                    
                    error_log("Parent upgrade redirect: student_id={$child['id']}, from=$package, to=$new_package");
                    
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
                        
                        // Calculate new subscription dates
                        $new_start_date = date('Y-m-d');
                        $new_end_date = date('Y-m-d', strtotime('+1 month'));
                        
                        $stmt = $pdo->prepare("UPDATE students SET package_selected = :package, subjects = :subjects, subscription_start_date = :start_date, subscription_end_date = :end_date, subscription_status = 'active', cancellation_requested_at = NULL WHERE id = :user_id");
                        $stmt->execute([
                            ':package' => $new_package, 
                            ':subjects' => $subjects_json, 
                            ':start_date' => $new_start_date,
                            ':end_date' => $new_end_date,
                            ':user_id' => $child['id']
                        ]);
                        
                        // Update enrollments
                        $stmt = $pdo->prepare("DELETE FROM enrollments WHERE user_id = :user_id");
                        $stmt->execute([':user_id' => $child['id']]);
                        
                        foreach ($selected_subjects as $subject) {
                            $stmt = $pdo->prepare("SELECT id FROM courses WHERE course_name = :course_name");
                            $stmt->execute([':course_name' => $subject]);
                            $course = $stmt->fetch(PDO::FETCH_ASSOC);
                            
                            if ($course) {
                                $stmt = $pdo->prepare("INSERT INTO enrollments (user_id, course_id, course_name, progress, lessons_remaining) VALUES (:user_id, :course_id, :course_name, 0, 0)");
                                $stmt->execute([
                                    ':user_id' => $child['id'],
                                    ':course_id' => $course['id'],
                                    ':course_name' => $subject
                                ]);
                            }
                        }
                        
                        // Log payment for downgrade (free)
                        $transaction_id = 'TXN-' . time() . '-' . $child['id'];
                        $stmt = $pdo->prepare("INSERT INTO payments (student_id, package, amount, payment_method, status, transaction_id, created_at) VALUES (:student_id, :package, :amount, 'system', 'completed', :transaction_id, NOW())");
                        $stmt->execute([
                            ':student_id' => $child['id'],
                            ':package' => $new_package,
                            ':amount' => $package_features[$new_package]['price'],
                            ':transaction_id' => $transaction_id
                        ]);
                        
                        // Add notification for student
                        $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, created_at) VALUES (:user_id, 'general', :message, NOW())");
                        $stmt->execute([
                            ':user_id' => $child['id'],
                            ':message' => "Your package has been downgraded to $new_package by your parent/guardian."
                        ]);
                        
                        // Add notification for parent
                        $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, created_at) VALUES (:user_id, 'general', :message, NOW())");
                        $stmt->execute([
                            ':user_id' => $parent_id,
                            ':message' => "You have successfully downgraded " . $child_name . "'s package to $new_package."
                        ]);
                        
                        $success = "Package downgraded to $new_package successfully!";
                        $package = $new_package;
                        $current_subjects = $selected_subjects;
                        $subject_count = count($current_subjects);
                        $features = $package_features[$new_package]['features'];
                        
                        // Refresh child data
                        $child['package_selected'] = $new_package;
                        $child['subjects'] = $subjects_json;
                        $child['subscription_start_date'] = $new_start_date;
                        $child['subscription_end_date'] = $new_end_date;
                        $child['subscription_status'] = 'active';
                        $child['cancellation_requested_at'] = null;
                    }
                }
            } elseif ($action === 'renew') {
                // FIXED: Store renewal data and temporarily switch to student session
                $_SESSION['renewal_data'] = [
                    'user_id' => $child['id'], // This is the STUDENT'S ID
                    'current_package' => $package,
                    'action' => 'renew',
                    'is_parent_renewal' => true,
                    'parent_id' => $parent_id
                ];
                
                // FIXED: Temporarily switch session to student for enroll.php
                $_SESSION['temp_student_id'] = $child['id'];
                $_SESSION['temp_original_role'] = $_SESSION['role'];
                $_SESSION['temp_original_user_id'] = $_SESSION['user_id'];
                
                error_log("Parent renewal redirect: student_id={$child['id']}, package=$package");
                
                header("Location: enroll.php?action=renew&package=" . urlencode($package));
                exit;
            } elseif ($action === 'cancel') {
                // Check if this is the confirmation step
                if (!isset($_POST['confirm_cancel']) || $_POST['confirm_cancel'] !== 'yes') {
                    echo "<script>
                        if (confirm('Are you 100% sure you want to cancel your child\\\\'s package? The subscription will remain active until the end of the current billing period.')) {
                            // Create a form and submit it with confirmation
                            var form = document.createElement('form');
                            form.method = 'POST';
                            form.action = '';
                            form.style.display = 'none';
                            
                            var confirmInput = document.createElement('input');
                            confirmInput.type = 'hidden';
                            confirmInput.name = 'confirm_cancel';
                            confirmInput.value = 'yes';
                            form.appendChild(confirmInput);
                            
                            var actionInput = document.createElement('input');
                            actionInput.type = 'hidden';
                            actionInput.name = 'package_action';
                            actionInput.value = 'cancel';
                            form.appendChild(actionInput);
                            
                            var updateInput = document.createElement('input');
                            updateInput.type = 'hidden';
                            updateInput.name = 'update_package';
                            updateInput.value = '1';
                            form.appendChild(updateInput);
                            
                            document.body.appendChild(form);
                            form.submit();
                        }
                    </script>";
                    exit;
                } else {
                    // This is the confirmation - process cancellation
                    $cancellation_date = date('Y-m-d H:i:s');
                    
                    $stmt = $pdo->prepare("UPDATE students SET cancellation_requested_at = :cancellation_date, subscription_status = 'cancelled' WHERE id = :user_id");
                    $stmt->execute([':cancellation_date' => $cancellation_date, ':user_id' => $child['id']]);
                    
                    // Add notification for student
                    $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, created_at) VALUES (:user_id, 'general', :message, NOW())");
                    $stmt->execute([
                        ':user_id' => $child['id'],
                        ':message' => "Your package cancellation is scheduled by your parent/guardian. You can access content until your subscription end date."
                    ]);
                    
                    // Add notification for parent
                    $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, created_at) VALUES (:user_id, 'general', :message, NOW())");
                    $stmt->execute([
                        ':user_id' => $parent_id,
                        ':message' => "You have scheduled cancellation for " . $child_name . "'s package. Access will continue until subscription end date."
                    ]);
                    
                    $success = "Package cancellation scheduled for " . $child_name . ". Access will continue until subscription end date.";
                    
                    // Refresh child data
                    $child['cancellation_requested_at'] = $cancellation_date;
                    $child['subscription_status'] = 'cancelled';
                    $subscription_status = 'cancelled';
                }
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
    <title>Package Details - NovaTech FET College</title>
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
        .subscription-status { 
            padding: 4px 12px; 
            border-radius: 20px; 
            font-size: 0.75rem; 
            font-weight: 600; 
            text-transform: uppercase; 
        }
        .status-active { background-color: #dcfce7; color: #166534; }
        .status-cancelled { background-color: #fef3c7; color: #d97706; }
        .status-expired { background-color: #fee2e2; color: #dc2626; }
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
                        <h3 class="font-semibold"><?php echo $parent_name; ?></h3>
                        <p class="text-gold text-sm">Parent Portal</p>
                        <?php if (!empty($parent['financier_relationship'])): ?>
                        <p class="text-white text-xs opacity-80"><?php echo htmlspecialchars($parent['financier_relationship']); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <nav class="space-y-2">
                <a href="parent_dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'parent_dashboard.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-home mr-3"></i><span>Dashboard</span>
                </a>
                <a href="child-progress.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'child-progress.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-chart-line mr-3"></i><span>Child's Progress</span>
                </a>
                <a href="child-courses.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'child-courses.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-book-open mr-3"></i><span>Enrolled Subjects</span>
                </a>
                <a href="child-timetable.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'child-timetable.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-calendar-alt mr-3"></i><span>Class Timetable</span>
                </a>
                <a href="exam-results.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'exam-results.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-clipboard-check mr-3"></i><span>Exam Results</span>
                </a>
				<a href="parent-messages.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'parent-messages.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                </a>
                <a href="parent_log_case.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'attendance.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-user-check mr-3"></i><span>Log Cases</span>
                </a>
                
                <a href="package-info.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'package-info.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-box mr-3"></i><span>Package Details</span>
                </a>
                <a href="parent_settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'parent-settings.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-cog mr-3"></i><span>Settings</span>
                </a>
                <a href="logout.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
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
                    <h1 class="text-xl font-bold text-navy">Package Details</h1>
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
                            <span class="text-navy font-medium"><?php echo $parent_name; ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Package Info Content -->
        <main class="container mx-auto px-6 py-8">
            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-bold text-navy">Package Details for <?php echo $child_name; ?></h2>
                    <?php if ($package): ?>
                    <span class="subscription-status status-<?php echo $subscription_status; ?>">
                        <?php 
                        if ($subscription_status === 'active') {
                            echo 'Active';
                        } elseif ($subscription_status === 'cancelled') {
                            echo 'Cancelled';
                        } else {
                            echo 'Expired';
                        }
                        ?>
                    </span>
                    <?php endif; ?>
                </div>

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
                            } elseif ($subscription_status === 'cancelled') {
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
                            <p class="text-red-700 font-semibold">Your child's subscription has expired. Please renew to access content.</p>
                            <button onclick="renewPackage('<?php echo $package; ?>')" class="mt-2 bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition">
                                Renew <?php echo $package; ?> Package
                            </button>
                        </div>
                        <?php elseif ($days_remaining <= 2 && $subscription_status !== 'cancelled'): ?>
                        <div class="mt-4 p-3 bg-yellow-100 border border-yellow-300 rounded">
                            <p class="text-yellow-700 font-semibold">Your child's subscription expires in <?php echo $days_remaining; ?> days. Please renew to avoid interruption.</p>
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
                        <p class="text-gray-600"><strong>Current Subjects:</strong> <?php echo $subject_count ? implode(', ', array_map('htmlspecialchars', $current_subjects)) : 'None'; ?></p>
                        <p class="text-gray-600"><strong>Features Included:</strong> 
                            <?php if ($package): ?>
                            <span class="text-sm text-gray-500"><?php echo implode(', ', $features); ?></span>
                            <?php else: ?>
                            None
                            <?php endif; ?>
                        </p>
                        <p class="text-gray-600"><strong>Price:</strong> R<?php echo $package ? $package_features[$package]['price'] : '0'; ?>/month</p>
                        <?php if (!empty($child['subscription_start_date'])): ?>
                        <p class="text-gray-600"><strong>Subscription Start:</strong> <?php echo htmlspecialchars($child['subscription_start_date']); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($child['subscription_end_date'])): ?>
                        <p class="text-gray-600"><strong>Subscription End:</strong> <?php echo htmlspecialchars($child['subscription_end_date']); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($child['cancellation_requested_at'])): ?>
                        <p class="text-gray-600"><strong>Cancellation Requested:</strong> <?php echo htmlspecialchars($child['cancellation_requested_at']); ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Manage Package Form -->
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

                        <div class="flex space-x-4 flex-wrap gap-2">
                            <?php if ($package !== 'Premium'): ?>
                            <button type="submit" name="package_action" value="upgrade" class="bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition">Upgrade Package</button>
                            <?php endif; ?>

                            <?php if ($package !== 'Basic' && $package): ?>
                            <button type="submit" name="package_action" value="downgrade" class="bg-gray-500 text-white py-2 px-4 rounded-lg hover:bg-gray-600 transition">Downgrade Package</button>
                            <?php endif; ?>

                            <!-- Renewal Button -->
                            <?php if ($package && $package !== 'Basic' && $subscription_status !== 'cancelled'): ?>
                            <button type="button" onclick="renewPackage('<?php echo $package; ?>')" class="bg-green-500 text-white py-2 px-4 rounded-lg hover:bg-green-600 transition">
                                Renew Package
                            </button>
                            <?php endif; ?>

                            <?php if ($package && $subscription_status !== 'cancelled'): ?>
                            <button type="button" onclick="confirmCancel()" class="bg-red-500 text-white py-2 px-4 rounded-lg hover:bg-red-600 transition">Cancel Package</button>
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

    if (menuButton && closeSidebar && sidebar && overlay) {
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
    }

    // Notification handling
    const notificationButton = document.getElementById('notificationButton');
    const notificationDropdown = document.getElementById('notificationDropdown');

    if (notificationButton && notificationDropdown) {
        notificationButton.addEventListener('click', () => {
            notificationDropdown.classList.toggle('hidden');
        });

        document.addEventListener('click', (e) => {
            if (!notificationButton.contains(e.target) && !notificationDropdown.contains(e.target)) {
                notificationDropdown.classList.add('hidden');
            }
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

    // Package cancellation confirmation - SIMPLE WORKING VERSION
    function confirmCancel() {
        console.log('Cancel button clicked');
        if (confirm('Are you 100% sure you want to cancel your child\'s package? The subscription will remain active until the end of the current billing period.')) {
            console.log('User confirmed cancellation');
            
            // Create a simple form submission
            const form = document.getElementById('packageForm');
            if (form) {
                // Add the confirmation
                const confirmInput = document.createElement('input');
                confirmInput.type = 'hidden';
                confirmInput.name = 'confirm_cancel';
                confirmInput.value = 'yes';
                form.appendChild(confirmInput);

                // Add the action
                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'package_action';
                actionInput.value = 'cancel';
                form.appendChild(actionInput);

                // Submit the form
                form.submit();
            } else {
                alert('Error: Form not found');
            }
        }
    }

    // Package renewal function - SIMPLE WORKING VERSION
    function renewPackage(currentPackage) {
        console.log('Renew button clicked for package:', currentPackage);
        if (confirm('Are you sure you want to renew your child\'s ' + currentPackage + ' package for another 30 days?')) {
            console.log('User confirmed renewal');
            
            // Create a simple form submission
            const form = document.getElementById('packageForm');
            if (form) {
                // Add the action
                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'package_action';
                actionInput.value = 'renew';
                form.appendChild(actionInput);

                // Add the package (required for validation)
                const packageInput = document.createElement('input');
                packageInput.type = 'hidden';
                packageInput.name = 'new_package';
                packageInput.value = currentPackage;
                form.appendChild(packageInput);

                // Submit the form
                form.submit();
            } else {
                alert('Error: Form not found');
            }
        }
    }

    // Test if everything is working
    document.addEventListener('DOMContentLoaded', function() {
        console.log('Page loaded - testing buttons');
        
        // Test cancel button
        const cancelBtn = document.querySelector('button[onclick*="confirmCancel"]');
        if (cancelBtn) {
            console.log('Cancel button found:', cancelBtn);
            // Add a test click handler to see if it's working
            cancelBtn.addEventListener('click', function(e) {
                console.log('Cancel button click event fired');
            });
        } else {
            console.error('Cancel button not found');
        }
        
        // Test renew button
        const renewBtn = document.querySelector('button[onclick*="renewPackage"]');
        if (renewBtn) {
            console.log('Renew button found:', renewBtn);
            // Add a test click handler to see if it's working
            renewBtn.addEventListener('click', function(e) {
                console.log('Renew button click event fired');
            });
        } else {
            console.error('Renew button not found');
        }
        
        // Test form
        const form = document.getElementById('packageForm');
        if (form) {
            console.log('Form found');
        } else {
            console.error('Form not found');
        }
    });

    // Auto-hide success messages after 5 seconds
    <?php if ($success): ?>
    setTimeout(() => {
        const successDiv = document.querySelector('.bg-green-100');
        if (successDiv) {
            successDiv.style.transition = 'opacity 0.5s ease';
            successDiv.style.opacity = '0';
            setTimeout(() => successDiv.remove(), 500);
        }
    }, 5000);
    <?php endif; ?>
</script>