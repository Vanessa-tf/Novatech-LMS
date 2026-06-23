<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Enable error display for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Check if user is logged in and has 'teacher' role
check_session();
if ($_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

// Initialize variables
$teacher_id = $_SESSION['user_id'];
$success_message = '';
$error_message = '';
$teacher_data = [];
$teacher_subjects = [];

try {
    // Fetch teacher details from users table
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = :teacher_id AND role = 'teacher'");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $teacher_data = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$teacher_data) {
        session_destroy();
        header("Location: login.php");
        exit;
    }

    // Get initials for avatar
    $initials = strtoupper(substr($teacher_data['first_name'], 0, 1) . substr($teacher_data['last_name'], 0, 1));

    // Fetch teacher subjects from users table (teacher_subjects column)
    if (!empty($teacher_data['teacher_subjects'])) {
        $teacher_subjects = json_decode($teacher_data['teacher_subjects'], true);
    }

    // Handle form submission
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $new_first_name = trim($_POST['first_name'] ?? '');
        $new_last_name = trim($_POST['last_name'] ?? '');
        $new_email = trim($_POST['email'] ?? '');
        $new_phone = trim($_POST['phone'] ?? '');
        $new_bio = trim($_POST['bio'] ?? '');
        $new_qualifications = trim($_POST['qualifications'] ?? '');
        $new_specialization = trim($_POST['specialization'] ?? '');
        $new_password = $_POST['password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';

        // Validate required fields
        if (empty($new_first_name) || empty($new_last_name) || empty($new_email)) {
            $error_message = "First name, last name, and email are required fields.";
        } 
        // Validate password if provided
        elseif (!empty($new_password) && $new_password !== $confirm_password) {
            $error_message = "New passwords do not match.";
        }
        elseif (!empty($new_password) && strlen($new_password) < 6) {
            $error_message = "Password must be at least 6 characters long.";
        }
        else {
            try {
                // Update teacher table
                $update_teacher_sql = "UPDATE users SET 
                    first_name = :first_name, 
                    last_name = :last_name, 
                    email = :email, 
                    phone = :phone,
                    bio = :bio,
                    qualifications = :qualifications,
                    specialization = :specialization
                    WHERE id = :id";
                
                $stmt = $pdo->prepare($update_teacher_sql);
                $stmt->execute([
                    'first_name' => $new_first_name,
                    'last_name' => $new_last_name,
                    'email' => $new_email,
                    'phone' => $new_phone,
                    'bio' => $new_bio,
                    'qualifications' => $new_qualifications,
                    'specialization' => $new_specialization,
                    'id' => $teacher_id
                ]);

                // Update password if provided
                if (!empty($new_password)) {
                    $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                    $update_password_sql = "UPDATE users SET password = :password WHERE id = :id";
                    $stmt = $pdo->prepare($update_password_sql);
                    $stmt->execute([
                        'password' => $hashed_password,
                        'id' => $teacher_id
                    ]);
                }

                // Refresh teacher data
                $stmt = $pdo->prepare("SELECT * FROM users WHERE id = :teacher_id");
                $stmt->execute(['teacher_id' => $teacher_id]);
                $teacher_data = $stmt->fetch(PDO::FETCH_ASSOC);

                // Refresh teacher subjects
                if (!empty($teacher_data['teacher_subjects'])) {
                    $teacher_subjects = json_decode($teacher_data['teacher_subjects'], true);
                }

                $success_message = "Profile updated successfully!";
                
            } catch (Exception $e) {
                $error_message = "Error updating profile: " . $e->getMessage();
            }
        }
    }

} catch (PDOException $e) {
    // Log the error for admin review
    error_log("Database error in teacher_settings.php: " . $e->getMessage());
    $error_message = "Unable to load profile data. Please try again later. Error: " . $e->getMessage();
} catch (Exception $e) {
    // Catch any other unexpected errors
    error_log("Unexpected error in teacher_settings.php: " . $e->getMessage());
    $error_message = "An unexpected error occurred. Please contact support. Error: " . $e->getMessage();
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
        .dashboard-card:hover { transform: translateY(-2px); box-shadow: 0 8px 16px rgba(0, 0, 0, 0.1); }
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .form-input:focus {
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(251, 191, 36, 0.1);
        }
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
                        <h3 class="font-semibold"><?php echo htmlspecialchars($teacher_data['first_name'] . ' ' . $teacher_data['last_name']); ?></h3>
                        <p class="text-gold text-sm">Teacher Portal</p>
                        <?php if (!empty($teacher_data['specialization'])): ?>
                        <p class="text-white text-xs opacity-80"><?php echo htmlspecialchars($teacher_data['specialization']); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <nav class="space-y-2">
                <a href="teacher_dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-tachometer-alt mr-3"></i><span>Dashboard</span>
                </a>
                <a href="my-students.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-users mr-3"></i><span>My Students</span>
                </a>
                <a href="my-subjects.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-book mr-3"></i><span>My Subjects</span>
                </a>
				<a href="teacher-schedule.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-calendar-alt mr-3"></i><span>Timetable</span>
                </a>
                <a href="teacher-live-lessons.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-video mr-3"></i><span>Live Lessons</span>
                </a>
                <a href="assignments.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-check-square mr-3"></i><span>Assignments</span>
                </a>
                <a href="teacher-messages.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                </a>
                <a href="teacher_settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold">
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
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars"></i></button>
                    <h1 class="text-xl font-bold text-navy">Settings</h1>
                    <div class="flex items-center space-x-4">
                        <div class="hidden md:block">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                    <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                                </div>
                                <span class="text-navy"><?php echo htmlspecialchars($teacher_data['first_name'] . ' ' . $teacher_data['last_name']); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Dashboard Content -->
        <main class="container mx-auto px-6 py-8">
            <?php if (isset($error_message) && !empty($error_message)): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-8">
                <p><?php echo $error_message; ?></p>
            </div>
            <?php endif; ?>

            <?php if (isset($success_message) && !empty($success_message)): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-8">
                <p><?php echo $success_message; ?></p>
            </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <!-- Left Column - Profile Information -->
                <div class="lg:col-span-2">
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h2 class="text-2xl font-bold text-navy mb-6">Update Profile</h2>
                        
                        <form method="POST" class="space-y-6">
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label for="first_name" class="block text-sm font-medium text-gray-700 mb-2">First Name</label>
                                    <input type="text" id="first_name" name="first_name" 
                                           value="<?php echo htmlspecialchars($teacher_data['first_name']); ?>" 
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold"
                                           required>
                                </div>
                                
                                <div>
                                    <label for="last_name" class="block text-sm font-medium text-gray-700 mb-2">Last Name</label>
                                    <input type="text" id="last_name" name="last_name" 
                                           value="<?php echo htmlspecialchars($teacher_data['last_name']); ?>" 
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold"
                                           required>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label for="email" class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                                    <input type="email" id="email" name="email" 
                                           value="<?php echo htmlspecialchars($teacher_data['email']); ?>" 
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold"
                                           required>
                                </div>
                                
                                <div>
                                    <label for="phone" class="block text-sm font-medium text-gray-700 mb-2">Phone Number</label>
                                    <input type="tel" id="phone" name="phone" 
                                           value="<?php echo htmlspecialchars($teacher_data['phone'] ?? ''); ?>" 
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold">
                                </div>
                            </div>

                            <div class="border-t pt-6">
                                <h3 class="text-lg font-semibold text-navy mb-4">Change Password</h3>
                                <p class="text-sm text-gray-600 mb-4">Leave blank to keep current password</p>
                                
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div>
                                        <label for="password" class="block text-sm font-medium text-gray-700 mb-2">New Password</label>
                                        <input type="password" id="password" name="password" 
                                               class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold"
                                               placeholder="Enter new password">
                                    </div>
                                    
                                    <div>
                                        <label for="confirm_password" class="block text-sm font-medium text-gray-700 mb-2">Confirm New Password</label>
                                        <input type="password" id="confirm_password" name="confirm_password" 
                                               class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold"
                                               placeholder="Confirm new password">
                                    </div>
                                </div>
                            </div>

                            <div class="flex justify-end space-x-4 pt-6">
                                <button type="button" onclick="resetForm()" class="px-6 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition">
                                    Reset
                                </button>
                                <button type="submit" class="px-6 py-2 bg-navy text-white rounded-lg hover:bg-opacity-90 transition">
                                    Save Profile Changes
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Right Column - Account Information -->
                <div class="space-y-6">
                    <!-- Account Summary -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h3 class="text-lg font-semibold text-navy mb-4">Account Information</h3>
                        <div class="space-y-3">
                            <div class="flex justify-between">
                                <span class="text-gray-600">Account Type:</span>
                                <span class="font-medium text-navy">Teacher Portal</span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-gray-600">Member Since:</span>
                                <span class="font-medium text-navy">
                                    <?php echo date('M Y', strtotime($teacher_data['join_date'] ?? 'now')); ?>
                                </span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-gray-600">Status:</span>
                                <span class="font-medium text-navy capitalize"><?php echo htmlspecialchars($teacher_data['status'] ?? 'active'); ?></span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-gray-600">Last Updated:</span>
                                <span class="font-medium text-navy">
                                    <?php echo date('M j, Y', strtotime($teacher_data['updated_at'] ?? 'now')); ?>
                                </span>
                            </div>
                        </div>
                    </div>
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
        
        if (menuButton) {
            menuButton.addEventListener('click', () => {
                sidebar.classList.add('active');
                overlay.classList.add('active');
            });
        }
        
        if (closeSidebar) {
            closeSidebar.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
        }
        
        if (overlay) {
            overlay.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
        }
        
        // Form reset function
        function resetForm() {
            document.querySelector('form').reset();
        }
        
        // Password confirmation validation
        const passwordField = document.getElementById('password');
        const confirmPasswordField = document.getElementById('confirm_password');
        
        function validatePassword() {
            if (passwordField.value !== confirmPasswordField.value) {
                confirmPasswordField.setCustomValidity("Passwords do not match");
            } else {
                confirmPasswordField.setCustomValidity("");
            }
        }
        
        if (passwordField && confirmPasswordField) {
            passwordField.addEventListener('input', validatePassword);
            confirmPasswordField.addEventListener('input', validatePassword);
        }
        
        // Auto-hide success/error messages after 5 seconds
        setTimeout(() => {
            const alerts = document.querySelectorAll('.bg-red-100, .bg-green-100');
            alerts.forEach(alert => {
                alert.style.display = 'none';
            });
        }, 5000);
    </script>
</body>
</html>