<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Enable error display for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Check if user is logged in and has 'parent' role
check_session();
if ($_SESSION['role'] !== 'parent') {
    header("Location: login.php");
    exit;
}

// Initialize variables
$parent_id = $_SESSION['user_id'];
$success_message = '';
$error_message = '';
$parent_data = [];
$children = [];

try {
    // Fetch parent details from financiers table
    $stmt = $pdo->prepare("SELECT f.*, s.financier_name, s.financier_relationship, s.financier_email, s.financier_phone, s.financier_id_passport
                           FROM financiers f 
                           LEFT JOIN students s ON f.student_id = s.id 
                           WHERE f.id = :parent_id");
    $stmt->execute(['parent_id' => $parent_id]);
    $parent_data = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$parent_data) {
        session_destroy();
        header("Location: login.php");
        exit;
    }

    // Parse financier_name into first name and surname
    $parent_name = !empty($parent_data['financier_name']) ? $parent_data['financier_name'] : '';
    $name_parts = explode(' ', $parent_name);
    $first_name = $name_parts[0] ?? '';
    $surname = $name_parts[1] ?? '';

    // Get initials for avatar
    $initials = strtoupper(substr($first_name, 0, 1) . substr($surname, 0, 1));

    // Fetch child/children linked to this parent
    $stmt = $pdo->prepare("SELECT s.id, s.first_name, s.surname, s.email 
                           FROM students s 
                           INNER JOIN financiers f ON s.id = f.student_id 
                           WHERE f.id = :parent_id");
    $stmt->execute(['parent_id' => $parent_id]);
    $children = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Handle form submission
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $new_first_name = trim($_POST['first_name'] ?? '');
        $new_surname = trim($_POST['surname'] ?? '');
        $new_email = trim($_POST['email'] ?? '');
        $new_phone = trim($_POST['phone'] ?? '');
        $new_id_passport = trim($_POST['id_passport'] ?? '');
        $new_relationship = trim($_POST['relationship'] ?? '');
        $new_password = $_POST['password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';

        // Validate required fields
        if (empty($new_first_name) || empty($new_surname) || empty($new_email)) {
            $error_message = "First name, surname, and email are required fields.";
        } 
        // Validate password if provided
        elseif (!empty($new_password) && $new_password !== $confirm_password) {
            $error_message = "New passwords do not match.";
        }
        elseif (!empty($new_password) && strlen($new_password) < 6) {
            $error_message = "Password must be at least 6 characters long.";
        }
        else {
            // Begin transaction
            $pdo->beginTransaction();

            try {
                // Update financier table
                $update_financier_sql = "UPDATE financiers SET email = :email WHERE id = :id";
                $stmt = $pdo->prepare($update_financier_sql);
                $stmt->execute([
                    'email' => $new_email,
                    'id' => $parent_id
                ]);

                // Update student table (financier information) ONLY if student_id is valid
                if ($parent_data['student_id']) {
                    $update_student_sql = "UPDATE students SET 
                        financier_name = :financier_name, 
                        financier_email = :financier_email, 
                        financier_phone = :financier_phone, 
                        financier_id_passport = :financier_id_passport,
                        financier_relationship = :financier_relationship 
                        WHERE id = :student_id";
                    
                    $stmt = $pdo->prepare($update_student_sql);
                    $stmt->execute([
                        'financier_name' => $new_first_name . ' ' . $new_surname,
                        'financier_email' => $new_email,
                        'financier_phone' => $new_phone,
                        'financier_id_passport' => $new_id_passport,
                        'financier_relationship' => $new_relationship,
                        'student_id' => $parent_data['student_id']
                    ]);
                }

                // Update password if provided
                if (!empty($new_password)) {
                    $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                    $update_password_sql = "UPDATE financiers SET password = :password WHERE id = :id";
                    $stmt = $pdo->prepare($update_password_sql);
                    $stmt->execute([
                        'password' => $hashed_password,
                        'id' => $parent_id
                    ]);
                }

                // Commit transaction
                $pdo->commit();

                // Refresh parent data
                $stmt = $pdo->prepare("SELECT f.*, s.financier_name, s.financier_relationship, s.financier_email, s.financier_phone, s.financier_id_passport
                                       FROM financiers f 
                                       LEFT JOIN students s ON f.student_id = s.id 
                                       WHERE f.id = :parent_id");
                $stmt->execute(['parent_id' => $parent_id]);
                $parent_data = $stmt->fetch(PDO::FETCH_ASSOC);

                $success_message = "Profile updated successfully!";
                
            } catch (Exception $e) {
                $pdo->rollBack();
                $error_message = "Error updating profile: " . $e->getMessage();
            }
        }
    }

} catch (PDOException $e) {
    // Log the error for admin review
    error_log("Database error in parent_settings.php: " . $e->getMessage());
    $error_message = "Unable to load profile data. Please try again later. Error: " . $e->getMessage();
} catch (Exception $e) {
    // Catch any other unexpected errors
    error_log("Unexpected error in parent_settings.php: " . $e->getMessage());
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
                        <h3 class="font-semibold"><?php echo htmlspecialchars($first_name . ' ' . $surname); ?></h3>
                        <p class="text-gold text-sm">Parent Portal</p>
                        <?php if (!empty($parent_data['financier_relationship'])): ?>
                        <p class="text-white text-xs opacity-80"><?php echo htmlspecialchars($parent_data['financier_relationship']); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                
                <?php if (!empty($children) && count($children) > 1): ?>
                <!-- Child Selector -->
                <div class="mt-4">
                    <button class="flex items-center justify-between w-full text-left text-sm text-white bg-white bg-opacity-10 rounded p-2" id="childSelector">
                        <span>Linked Children: <?php echo count($children); ?></span>
                        <i class="fas fa-chevron-down"></i>
                    </button>
                    <div id="childList" class="child-selector bg-white bg-opacity-5 rounded mt-2">
                        <?php foreach ($children as $child): 
                            $child_full_name = htmlspecialchars($child['first_name'] . ' ' . $child['surname']);
                        ?>
                        <div class="block w-full text-left text-sm text-white p-2 rounded">
                            <?php echo $child_full_name; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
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
                <a href="parent_settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold">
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
                                <span class="text-navy"><?php echo htmlspecialchars($first_name . ' ' . $surname); ?></span>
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
                                           value="<?php echo htmlspecialchars($first_name); ?>" 
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold"
                                           required>
                                </div>
                                
                                <div>
                                    <label for="surname" class="block text-sm font-medium text-gray-700 mb-2">Surname</label>
                                    <input type="text" id="surname" name="surname" 
                                           value="<?php echo htmlspecialchars($surname); ?>" 
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold"
                                           required>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label for="email" class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                                    <input type="email" id="email" name="email" 
                                           value="<?php echo htmlspecialchars($parent_data['email'] ?? $parent_data['financier_email'] ?? ''); ?>" 
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold"
                                           required>
                                </div>
                                
                                <div>
                                    <label for="phone" class="block text-sm font-medium text-gray-700 mb-2">Phone Number</label>
                                    <input type="tel" id="phone" name="phone" 
                                           value="<?php echo htmlspecialchars($parent_data['financier_phone'] ?? $parent_data['phone'] ?? ''); ?>" 
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold">
                                </div>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label for="id_passport" class="block text-sm font-medium text-gray-700 mb-2">ID/Passport Number</label>
                                    <input type="text" id="id_passport" name="id_passport" 
                                           value="<?php echo htmlspecialchars($parent_data['financier_id_passport'] ?? ''); ?>" 
                                           class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold">
                                </div>
                                
                                <div>
                                    <label for="relationship" class="block text-sm font-medium text-gray-700 mb-2">Relationship to Student</label>
                                    <select id="relationship" name="relationship" 
                                            class="w-full px-4 py-2 border border-gray-300 rounded-lg form-input focus:outline-none focus:border-gold">
                                        <option value="Parent" <?php echo ($parent_data['financier_relationship'] ?? '') == 'Parent' ? 'selected' : ''; ?>>Parent</option>
                                        <option value="Guardian" <?php echo ($parent_data['financier_relationship'] ?? '') == 'Guardian' ? 'selected' : ''; ?>>Guardian</option>
                                        <option value="Sibling" <?php echo ($parent_data['financier_relationship'] ?? '') == 'Sibling' ? 'selected' : ''; ?>>Sibling</option>
                                        <option value="Other" <?php echo ($parent_data['financier_relationship'] ?? '') == 'Other' ? 'selected' : ''; ?>>Other</option>
                                    </select>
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
                                <span class="font-medium text-navy">Parent Portal</span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-gray-600">Member Since:</span>
                                <span class="font-medium text-navy">
                                    <?php echo date('M Y', strtotime($parent_data['created_at'] ?? 'now')); ?>
                                </span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-gray-600">Linked Students:</span>
                                <span class="font-medium text-navy"><?php echo count($children); ?></span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-gray-600">Last Updated:</span>
                                <span class="font-medium text-navy">
                                    <?php echo date('M j, Y', strtotime($parent_data['updated_at'] ?? 'now')); ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Linked Students -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h3 class="text-lg font-semibold text-navy mb-4">Linked Students</h3>
                        <div class="space-y-3">
                            <?php if (empty($children)): ?>
                                <p class="text-gray-600 text-sm">No students linked to your account.</p>
                            <?php else: ?>
                                <?php foreach ($children as $child): ?>
                                <div class="flex items-center p-3 border border-gray-200 rounded-lg">
                                    <div class="w-10 h-10 bg-gold rounded-full flex items-center justify-center mr-3">
                                        <span class="text-navy font-bold text-sm">
                                            <?php echo strtoupper(substr($child['first_name'], 0, 1) . substr($child['surname'], 0, 1)); ?>
                                        </span>
                                    </div>
                                    <div>
                                        <h4 class="font-medium text-navy text-sm"><?php echo htmlspecialchars($child['first_name'] . ' ' . $child['surname']); ?></h4>
                                        <p class="text-xs text-gray-600"><?php echo htmlspecialchars($child['email']); ?></p>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Quick Actions -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h3 class="text-lg font-semibold text-navy mb-4">Quick Actions</h3>
                        <div class="space-y-3">
                            <a href="package-info.php" class="flex items-center p-3 border border-gray-200 rounded-lg hover:bg-gray-50 transition">
                                <i class="fas fa-box text-gold mr-3"></i>
                                <span class="text-sm text-gray-700">View Package Details</span>
                            </a>
                            <a href="parent_dashboard.php" class="flex items-center p-3 border border-gray-200 rounded-lg hover:bg-gray-50 transition">
                                <i class="fas fa-home text-gold mr-3"></i>
                                <span class="text-sm text-gray-700">Back to Dashboard</span>
                            </a>
                            <a href="logout.php" class="flex items-center p-3 border border-red-200 rounded-lg hover:bg-red-50 transition">
                                <i class="fas fa-sign-out-alt text-red-600 mr-3"></i>
                                <span class="text-sm text-red-700">Logout</span>
                            </a>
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
        
        // Child selector toggle
        const childSelector = document.getElementById('childSelector');
        if (childSelector) {
            childSelector.addEventListener('click', () => {
                const childList = document.getElementById('childList');
                childList.classList.toggle('active');
                
                const icon = childSelector.querySelector('i');
                if (childList.classList.contains('active')) {
                    icon.classList.remove('fa-chevron-down');
                    icon.classList.add('fa-chevron-up');
                } else {
                    icon.classList.remove('fa-chevron-up');
                    icon.classList.add('fa-chevron-down');
                }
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