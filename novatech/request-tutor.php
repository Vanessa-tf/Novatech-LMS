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

// Initialize variables
$error = '';
$success = '';
$username = '';
$initials = '';
$courses = [];
$show_confirmation = false;

// Check if student has Premium package
$user_id = $_SESSION['user_id'];
try {
    $stmt = $pdo->prepare("SELECT package_selected, first_name, surname FROM students WHERE id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$student) {
        $_SESSION['error'] = "Student profile not found.";
        header("Location: login.php");
        exit;
    }
    
    if ($student['package_selected'] !== 'Premium') {
        $_SESSION['error'] = "Tutor services are only available for Premium package students.";
        header("Location: my-courses.php");
        exit;
    }
    
    $username = htmlspecialchars($student['first_name']);
    $full_name = htmlspecialchars($student['first_name'] . ' ' . $student['surname']);
    $initials = strtoupper(substr($student['first_name'], 0, 1) . substr($student['surname'], 0, 1));
    
} catch (PDOException $e) {
    error_log("Error checking package: " . $e->getMessage());
    $_SESSION['error'] = "Error verifying your package. Please try again.";
    header("Location: my-courses.php");
    exit;
}

// Fetch enrolled courses for the student
try {
    $stmt = $pdo->prepare("SELECT e.course_id, c.course_name 
                          FROM enrollments e 
                          JOIN courses c ON e.course_id = c.id 
                          WHERE e.user_id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching courses: " . $e->getMessage());
    $error = "Error loading your subjects. Please try again.";
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $course_id = $_POST['course_id'] ?? '';
    $preferred_days = $_POST['preferred_days'] ?? [];
    $preferred_time = $_POST['preferred_time'] ?? '';
    $specific_topics = $_POST['specific_topics'] ?? '';
    $learning_goals = $_POST['learning_goals'] ?? '';
    
    error_log("=== TUTOR REQUEST DEBUG START ===");
    error_log("Form submitted by user_id: " . $user_id . ", course_id: " . $course_id);
    
    // Validate input
    if (empty($course_id)) {
        $error = "Please select a subject.";
        error_log("DEBUG: No course selected");
    } else {
        try {
            // Check if student is already enrolled in this course
            $stmt = $pdo->prepare("SELECT id FROM enrollments WHERE user_id = :user_id AND course_id = :course_id");
            $stmt->execute(['user_id' => $user_id, 'course_id' => $course_id]);
            $enrollment = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$enrollment) {
                $error = "You are not enrolled in this subject.";
                error_log("DEBUG: Student not enrolled in course: " . $course_id);
            } else {
                // Check for existing pending request for this course
                $stmt = $pdo->prepare("SELECT id FROM tutor_requests WHERE student_id = :user_id AND course_id = :course_id AND status = 'pending'");
                $stmt->execute(['user_id' => $user_id, 'course_id' => $course_id]);
                $existing_request = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($existing_request) {
                    $error = "You already have a pending tutor request for this subject.";
                    error_log("DEBUG: Existing pending request found for this course");
                } else {
                    // Get course name for notification
                    $stmt = $pdo->prepare("SELECT course_name FROM courses WHERE id = :course_id");
                    $stmt->execute(['course_id' => $course_id]);
                    $course = $stmt->fetch(PDO::FETCH_ASSOC);
                    $course_name = $course['course_name'] ?? 'Unknown Subject';
                    
                    error_log("DEBUG: Creating request for course: " . $course_name);
                    
                    // Find the specific teacher assigned to this student for this course
                    $assigned_teacher = null;
                    try {
                        $stmt = $pdo->prepare("
                            SELECT u.id, u.first_name, u.last_name, u.email 
                            FROM student_teacher_assignments sta 
                            JOIN users u ON sta.teacher_id = u.id 
                            WHERE sta.student_id = :student_id AND sta.course_id = :course_id 
                            AND u.role = 'teacher'
                            LIMIT 1
                        ");
                        $stmt->execute([
                            'student_id' => $user_id,
                            'course_id' => $course_id
                        ]);
                        $assigned_teacher = $stmt->fetch(PDO::FETCH_ASSOC);
                        
                        if ($assigned_teacher) {
                            error_log("DEBUG: Found assigned teacher: " . $assigned_teacher['first_name'] . " " . $assigned_teacher['last_name'] . " (ID: " . $assigned_teacher['id'] . ")");
                        } else {
                            error_log("DEBUG: No specific teacher assigned for student " . $user_id . " in course " . $course_id);
                            
                            // Try to find any teacher who teaches this subject
                            $stmt = $pdo->prepare("
                                SELECT u.id, u.first_name, u.last_name, u.email 
                                FROM users u 
                                WHERE u.role = 'teacher' 
                                AND (u.tutor_subjects LIKE :course_name OR u.id IN (
                                    SELECT teacher_id FROM student_teacher_assignments WHERE course_id = :course_id
                                ))
                                LIMIT 1
                            ");
                            $stmt->execute([
                                'course_name' => '%' . $course_name . '%',
                                'course_id' => $course_id
                            ]);
                            $assigned_teacher = $stmt->fetch(PDO::FETCH_ASSOC);
                            
                            if ($assigned_teacher) {
                                error_log("DEBUG: Found alternative teacher: " . $assigned_teacher['first_name'] . " " . $assigned_teacher['last_name']);
                            } else {
                                error_log("DEBUG: No teacher found for this course at all");
                            }
                        }
                    } catch (PDOException $e) {
                        error_log("DEBUG ERROR in teacher assignment lookup: " . $e->getMessage());
                        // Continue even if teacher lookup fails - we'll still create the request
                    }
                    
                    // Start transaction to ensure data consistency
                    $pdo->beginTransaction();
                    
                    try {
                        // Prepare preferred days as JSON
                        $preferred_days_json = !empty($preferred_days) ? json_encode($preferred_days) : null;
                        
                        // Insert tutor request WITH the assigned teacher
                        $stmt = $pdo->prepare("INSERT INTO tutor_requests 
                                              (student_id, course_id, assigned_tutor_id, preferred_days, preferred_times, specific_topics, learning_goals, status, created_at) 
                                              VALUES (:student_id, :course_id, :assigned_tutor_id, :preferred_days, :preferred_times, :specific_topics, :learning_goals, 'pending', NOW())");
                        
                        $insert_data = [
                            'student_id' => $user_id,
                            'course_id' => $course_id,
                            'assigned_tutor_id' => $assigned_teacher ? $assigned_teacher['id'] : null,
                            'preferred_days' => $preferred_days_json,
                            'preferred_times' => $preferred_time,
                            'specific_topics' => $specific_topics,
                            'learning_goals' => $learning_goals
                        ];
                        
                        error_log("DEBUG: Insert data: " . print_r($insert_data, true));
                        
                        $result = $stmt->execute($insert_data);
                        
                        if (!$result) {
                            throw new PDOException("Failed to execute insert statement");
                        }
                        
                        $request_id = $pdo->lastInsertId();
                        error_log("DEBUG: Request created with ID: " . $request_id . ", Assigned to teacher: " . ($assigned_teacher ? $assigned_teacher['id'] : 'None'));
                        
                        // Create notification for the assigned teacher (only if teacher was found)
                        if ($assigned_teacher) {
                            // Use direct messages instead of notifications for teachers
                            $direct_message = "Hello " . $assigned_teacher['first_name'] . ", you have a new tutor request for " . $course_name . " from student " . $full_name . ". Please check your tutor requests dashboard. Specific topics: " . ($specific_topics ?: 'General help');
                            
                            $stmt = $pdo->prepare("INSERT INTO direct_messages 
                                                  (sender_id, receiver_id, message, created_at, is_read) 
                                                  VALUES (:student_id, :teacher_id, :message, NOW(), 0)");
                            $stmt->execute([
                                'student_id' => $user_id,
                                'teacher_id' => $assigned_teacher['id'],
                                'message' => $direct_message
                            ]);
                            error_log("DEBUG: Direct message sent to teacher");
                        } else {
                            error_log("DEBUG: No teacher assigned - notification not sent");
                        }
                        
                        // Create notification for student about their request
                        $student_notification = "Your tutor request for " . $course_name . " has been submitted successfully. " . 
                                              ($assigned_teacher ? "Your assigned tutor (" . $assigned_teacher['first_name'] . " " . $assigned_teacher['last_name'] . ") will contact you within 24 hours." : "Your request will be assigned to a tutor soon.");
                        
                        $stmt = $pdo->prepare("INSERT INTO notifications 
                                              (user_id, type, message, is_read, created_at) 
                                              VALUES (:student_id, 'tutor_request', :message, 0, NOW())");
                        $stmt->execute([
                            'student_id' => $user_id,
                            'message' => $student_notification
                        ]);
                        error_log("DEBUG: Notification created for student");
                        
                        // Commit the transaction if everything succeeded
                        $pdo->commit();
                        
                        // Set success message and flag to show confirmation
                        $success = "Tutor request submitted successfully! " . 
                                  ($assigned_teacher ? "Your assigned tutor (" . $assigned_teacher['first_name'] . " " . $assigned_teacher['last_name'] . ") will contact you within 24 hours." : "Your request has been submitted and will be assigned to a tutor soon.");
                        
                        $show_confirmation = true;
                        
                        error_log("DEBUG: Success - staying on same page with confirmation");
                        error_log("=== TUTOR REQUEST DEBUG END ===");
                        
                    } catch (PDOException $e) {
                        // Rollback the transaction if any part failed
                        $pdo->rollBack();
                        error_log("DEBUG ERROR in transaction: " . $e->getMessage());
                        error_log("DEBUG ERROR details: " . print_r($stmt->errorInfo(), true));
                        $error = "Error saving your request. Please try again.";
                    }
                }
            }
        } catch (PDOException $e) {
            error_log("DEBUG ERROR: " . $e->getMessage());
            $error = "Error submitting request. Please try again.";
        }
    }
    error_log("=== TUTOR REQUEST DEBUG END WITH ERRORS ===");
}

// Define package features for sidebar
$package_features = array(
    'Premium' => array(
        'subjects' => 4,
        'features' => array('courses', 'past_papers', 'live_lessons', 'progress_tracking', 'mock_exams', 'social_forums', 'tutor_support')
    )
);
$features = $package_features['Premium']['features'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Tutor - NovaTech FET College</title>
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
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .confirmation-box {
            border-left: 4px solid #10B981;
            animation: slideIn 0.5s ease-out;
        }
        @keyframes slideIn {
            from { transform: translateY(-10px); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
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
                        <h3 class="font-semibold"><?php echo $username; ?></h3>
                        <p class="text-gold text-sm">Premium Package</p>
                    </div>
                </div>
            </div>
            <nav class="space-y-2">
                <a href="student-dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-home mr-3"></i><span>Dashboard</span>
                </a>
                <a href="my-courses.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold">
                    <i class="fas fa-book-open mr-3"></i><span>My Subjects</span>
                </a>
                <a href="past-papers.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-file-alt mr-3"></i><span>Past Papers</span>
                </a>
                <a href="live-lessons.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-video mr-3"></i><span>Live Lessons</span>
                </a>
                <a href="progress-tracking.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-chart-line mr-3"></i><span>Progress Tracking</span>
                </a>
                <a href="study-groups.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-users mr-3"></i><span>Social Chatroom</span>
                </a>
                <a href="schedule.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-calendar-alt mr-3"></i><span>Timetable</span>
                </a>
                <a href="log_case.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-life-ring mr-3"></i><span>Log Cases</span>
                </a>
                <a href="settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-cog mr-3"></i><span>My Profile</span>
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
                    <h1 class="text-xl font-bold text-navy">Request Tutor Support</h1>
                    <div class="flex items-center space-x-4">
                        <div class="flex items-center">
                            <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                            </div>
                            <span class="text-navy hidden md:block"><?php echo $username; ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Request Tutor Content -->
        <main class="container mx-auto px-6 py-8">
            <div class="bg-white rounded-xl shadow-lg p-6 max-w-2xl mx-auto">
                <div class="mb-6">
                    <h2 class="text-2xl font-bold text-navy mb-2">Request One-on-One Tutor Support</h2>
                    <p class="text-gray-600">As a Premium package student, you're eligible for personalized tutor support. Fill out the form below and we'll match you with your assigned tutor.</p>
                </div>

                <?php if (isset($_SESSION['error'])): ?>
                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                        <?php echo htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?>
                    </div>
                <?php endif; ?>

                <?php if (isset($_SESSION['success'])): ?>
                    <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
                        <?php echo htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($error)): ?>
                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                        <strong>Error:</strong> <?php echo htmlspecialchars($error); ?>
                    </div>
                <?php endif; ?>

                <?php if ($show_confirmation && !empty($success)): ?>
                    <div class="confirmation-box bg-green-50 border border-green-200 text-green-800 px-6 py-6 rounded-lg mb-6">
                        <div class="flex items-start">
                            <div class="flex-shrink-0">
                                <i class="fas fa-check-circle text-green-500 text-2xl"></i>
                            </div>
                            <div class="ml-4">
                                <h3 class="text-lg font-semibold text-green-800 mb-2">Request Submitted Successfully!</h3>
                                <p class="text-green-700 mb-4"><?php echo htmlspecialchars($success); ?></p>
                                <div class="bg-green-100 border border-green-200 rounded-lg p-4">
                                    <h4 class="font-semibold text-green-800 mb-2">What happens next?</h4>
                                    <ul class="text-green-700 text-sm space-y-1">
                                        <li>• Your assigned tutor will review your request</li>
                                        <li>• You'll receive a notification when your request is approved</li>
                                        <li>• The tutor will contact you within 24 hours</li>
                                        <li>• Check your messages for scheduling details</li>
                                    </ul>
                                </div>
                                <div class="mt-4 flex space-x-4">
                                    <a href="my-courses.php" class="bg-green-600 text-white px-4 py-2 rounded-md font-semibold hover:bg-green-700 transition duration-200">
                                        <i class="fas fa-book-open mr-2"></i>Back to My Subjects
                                    </a>
                                    <button onclick="resetForm()" class="bg-gold text-navy px-4 py-2 rounded-md font-semibold hover:bg-yellow-500 transition duration-200">
                                        <i class="fas fa-plus mr-2"></i>Request Another Tutor
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (empty($courses)): ?>
                    <div class="bg-yellow-100 border border-yellow-400 text-yellow-700 px-4 py-3 rounded mb-4">
                        <strong>Notice:</strong> You are not enrolled in any subjects yet. Please enroll in subjects first to request tutor support.
                    </div>
                <?php elseif (!$show_confirmation): ?>
                    <form method="POST" id="tutorRequestForm" class="space-y-6">
                        <!-- Subject Selection -->
                        <div>
                            <label for="course_id" class="block text-sm font-medium text-gray-700 mb-2">Select Subject *</label>
                            <select id="course_id" name="course_id" required class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold focus:border-transparent">
                                <option value="">Choose a subject...</option>
                                <?php foreach ($courses as $course): ?>
                                    <option value="<?php echo $course['course_id']; ?>" <?php echo (isset($_POST['course_id']) && $_POST['course_id'] == $course['course_id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($course['course_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="text-sm text-gray-500 mt-1">Your request will be sent to your assigned teacher for this subject</p>
                        </div>

                        <!-- Preferred Days -->
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Preferred Days</label>
                            <div class="grid grid-cols-2 md:grid-cols-4 gap-2">
                                <?php 
                                $days = array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday');
                                foreach ($days as $day): 
                                    $checked = isset($_POST['preferred_days']) && in_array($day, $_POST['preferred_days']) ? 'checked' : '';
                                ?>
                                    <label class="flex items-center">
                                        <input type="checkbox" name="preferred_days[]" value="<?php echo $day; ?>" <?php echo $checked; ?> class="mr-2">
                                        <span class="text-sm"><?php echo $day; ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- Preferred Time -->
                        <div>
                            <label for="preferred_time" class="block text-sm font-medium text-gray-700 mb-2">Preferred Time Slot</label>
                            <select id="preferred_time" name="preferred_time" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold focus:border-transparent">
                                <option value="">Any time</option>
                                <option value="Morning (8:00-11:00)" <?php echo (isset($_POST['preferred_time']) && $_POST['preferred_time'] == 'Morning (8:00-11:00)') ? 'selected' : ''; ?>>Morning (8:00-11:00)</option>
                                <option value="Afternoon (12:00-15:00)" <?php echo (isset($_POST['preferred_time']) && $_POST['preferred_time'] == 'Afternoon (12:00-15:00)') ? 'selected' : ''; ?>>Afternoon (12:00-15:00)</option>
                                <option value="Evening (16:00-19:00)" <?php echo (isset($_POST['preferred_time']) && $_POST['preferred_time'] == 'Evening (16:00-19:00)') ? 'selected' : ''; ?>>Evening (16:00-19:00)</option>
                            </select>
                        </div>

                        <!-- Specific Topics -->
                        <div>
                            <label for="specific_topics" class="block text-sm font-medium text-gray-700 mb-2">Specific Topics/Areas of Difficulty</label>
                            <textarea id="specific_topics" name="specific_topics" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold focus:border-transparent" placeholder="e.g., Algebra, Chemical reactions, Essay writing..."><?php echo isset($_POST['specific_topics']) ? htmlspecialchars($_POST['specific_topics']) : ''; ?></textarea>
                        </div>

                        <!-- Learning Goals -->
                        <div>
                            <label for="learning_goals" class="block text-sm font-medium text-gray-700 mb-2">Learning Goals</label>
                            <textarea id="learning_goals" name="learning_goals" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold focus:border-transparent" placeholder="What do you hope to achieve with tutor support?"><?php echo isset($_POST['learning_goals']) ? htmlspecialchars($_POST['learning_goals']) : ''; ?></textarea>
                        </div>

                        <!-- Submit Buttons -->
                        <div class="flex space-x-4 pt-4">
                            <button type="submit" class="bg-gold text-navy px-6 py-2 rounded-md font-semibold hover:bg-yellow-500 transition duration-200">
                                <i class="fas fa-paper-plane mr-2"></i>Submit Request
                            </button>
                            <a href="my-courses.php" class="bg-gray-300 text-gray-700 px-6 py-2 rounded-md font-semibold hover:bg-gray-400 transition duration-200 text-center">
                                <i class="fas fa-times mr-2"></i>Cancel
                            </a>
                        </div>
                    </form>

                    <!-- Tutor Support Information -->
                    <div class="mt-8 p-4 bg-blue-50 rounded-lg">
                        <h3 class="font-semibold text-navy mb-2">What to Expect:</h3>
                        <ul class="text-sm text-gray-600 space-y-1">
                            <li>• Your request will be sent directly to your assigned teacher for this subject</li>
                            <li>• Your assigned teacher will contact you within 24 hours</li>
                            <li>• Sessions are typically 1-2 hours per week</li>
                            <li>• All sessions include Microsoft Teams links</li>
                            <li>• Tutor sessions will appear on your timetable in blue</li>
                            <li>• You can request up to 2 tutor sessions per subject per month</li>
                        </ul>
                    </div>
                <?php endif; ?>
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

        // Function to reset the form and show it again
        function resetForm() {
            // Hide the confirmation message
            const confirmationBox = document.querySelector('.confirmation-box');
            if (confirmationBox) {
                confirmationBox.style.display = 'none';
            }
            
            // Show the form
            const form = document.getElementById('tutorRequestForm');
            if (form) {
                form.style.display = 'block';
                form.reset(); // Reset all form fields
            }
            
            // Scroll to the top of the form
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        // Auto-scroll to confirmation message if it exists
        document.addEventListener('DOMContentLoaded', function() {
            const confirmationBox = document.querySelector('.confirmation-box');
            if (confirmationBox) {
                confirmationBox.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    </script>
</body>
</html>