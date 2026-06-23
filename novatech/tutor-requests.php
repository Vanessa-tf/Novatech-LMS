<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Check if user is logged in and has 'teacher' role
check_session();
if ($_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

$teacher_id = $_SESSION['user_id'];

// Fetch teacher details
try {
    $stmt = $pdo->prepare("SELECT first_name, last_name, email, tutor_subjects FROM users WHERE id = :teacher_id");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$teacher) {
        $_SESSION['error'] = "Teacher profile not found.";
        header("Location: login.php");
        exit;
    }
    
    $username = htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name']);
    $initials = strtoupper(substr($teacher['first_name'], 0, 1) . substr($teacher['last_name'], 0, 1));
} catch (PDOException $e) {
    error_log("Error fetching teacher details: " . $e->getMessage());
    $_SESSION['error'] = "Error loading profile.";
    header("Location: login.php");
    exit;
}

error_log("=== TUTOR-REQUESTS DEBUG FOR TEACHER ID: " . $teacher_id . " ===");

// Fetch subjects this teacher teaches - SIMPLIFIED LOGIC
$teacher_subjects = [];
$teacher_subject_ids = [];

try {
    // Method 1: Check tutor_subjects from users table
    $tutor_subjects_json = $teacher['tutor_subjects'] ?? '[]';
    $tutor_subjects = json_decode($tutor_subjects_json, true) ?? [];
    
    if (!empty($tutor_subjects)) {
        error_log("DEBUG: Found tutor_subjects: " . json_encode($tutor_subjects));
        
        // Get course IDs for these subject names
        if (count($tutor_subjects) > 0) {
            $placeholders = str_repeat('?,', count($tutor_subjects) - 1) . '?';
            $stmt = $pdo->prepare("SELECT id, course_name FROM courses WHERE course_name IN ($placeholders)");
            $stmt->execute($tutor_subjects);
            $teacher_subjects = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $teacher_subject_ids = array_column($teacher_subjects, 'id');
        }
    }
    
    // Method 2: Check student_teacher_assignments as fallback
    if (empty($teacher_subjects)) {
        $stmt = $pdo->prepare("SELECT DISTINCT c.id as course_id, c.course_name 
                              FROM student_teacher_assignments sta 
                              JOIN courses c ON sta.course_id = c.id 
                              WHERE sta.teacher_id = :teacher_id");
        $stmt->execute(['teacher_id' => $teacher_id]);
        $teacher_subjects = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $teacher_subject_ids = array_column($teacher_subjects, 'course_id');
    }
    
    error_log("DEBUG: Teacher subjects found: " . count($teacher_subjects));
    error_log("DEBUG: Subject IDs: " . json_encode($teacher_subject_ids));
    
} catch (PDOException $e) {
    error_log("Error fetching teacher subjects: " . $e->getMessage());
}

// Fetch tutor requests - ONLY those assigned to this teacher
$tutor_requests = [];
try {
    // Get requests where this teacher is specifically assigned
    $sql = "SELECT tr.*, 
                   c.course_name,
                   s.first_name, 
                   s.surname, 
                   s.email as student_email,
                   u.first_name as tutor_first_name,
                   u.last_name as tutor_last_name
            FROM tutor_requests tr
            JOIN courses c ON tr.course_id = c.id
            JOIN students s ON tr.student_id = s.id
            LEFT JOIN users u ON tr.assigned_tutor_id = u.id
            WHERE tr.assigned_tutor_id = :teacher_id
            ORDER BY tr.created_at DESC";
    
    error_log("DEBUG: Query: " . $sql);
    error_log("DEBUG: Teacher ID: " . $teacher_id);
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['teacher_id' => $teacher_id]);
    $tutor_requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    error_log("DEBUG: Found " . count($tutor_requests) . " tutor requests assigned to teacher");
    
    // Debug: Show request details
    foreach ($tutor_requests as $req) {
        error_log("DEBUG Request: ID=" . $req['id'] . ", Course=" . $req['course_name'] . ", Student=" . $req['first_name'] . " " . $req['surname'] . ", Status=" . $req['status'] . ", Assigned Tutor=" . $req['assigned_tutor_id']);
    }
    
} catch (PDOException $e) {
    error_log("Error fetching tutor requests: " . $e->getMessage());
    error_log("SQL Error: " . $e->getMessage());
}

error_log("=== TUTOR-REQUESTS DEBUG END ===");

// Handle request actions (approve/reject/complete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && isset($_POST['request_id'])) {
        $request_id = $_POST['request_id'];
        $action = $_POST['action'];
        
        error_log("=== TUTOR REQUEST ACTION DEBUG ===");
        error_log("Action: " . $action . " on request ID: " . $request_id . " by teacher: " . $teacher_id);
        
        try {
            // Verify the request belongs to this teacher
            $stmt = $pdo->prepare("SELECT tr.id, tr.student_id, tr.course_id
                                  FROM tutor_requests tr
                                  WHERE tr.id = :request_id 
                                  AND tr.assigned_tutor_id = :teacher_id");
            $stmt->execute([
                'request_id' => $request_id, 
                'teacher_id' => $teacher_id
            ]);
            $valid_request = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$valid_request) {
                $_SESSION['error'] = "Unauthorized action or request not found.";
                error_log("DEBUG: Unauthorized action - request not assigned to this teacher");
                header("Location: tutor-requests.php");
                exit;
            }
            
            // Start transaction for data consistency
            $pdo->beginTransaction();
            
            try {
                switch ($action) {
                    case 'approve':
                        // Validate required fields
                        if (empty($_POST['scheduled_day']) || empty($_POST['scheduled_start_time']) || empty($_POST['scheduled_end_time'])) {
                            throw new Exception("All scheduling fields are required.");
                        }
                        
                        // Generate Teams link
                        $teams_link = "https://teams.microsoft.com/l/meetup-join/" . 
                                     uniqid() . "_" . $request_id . "@thread.v2";
                        
                        $stmt = $pdo->prepare("UPDATE tutor_requests 
                                              SET status = 'approved',
                                                  scheduled_day = :day,
                                                  scheduled_start_time = :start_time,
                                                  scheduled_end_time = :end_time,
                                                  teams_link = :teams_link,
                                                  notes = :notes,
                                                  updated_at = NOW()
                                              WHERE id = :request_id");
                        
                        $stmt->execute([
                            'day' => $_POST['scheduled_day'],
                            'start_time' => $_POST['scheduled_start_time'],
                            'end_time' => $_POST['scheduled_end_time'],
                            'teams_link' => $teams_link,
                            'notes' => $_POST['notes'] ?? '',
                            'request_id' => $request_id
                        ]);
                        
                        // Send notification to student
                        $request_info = $pdo->prepare("SELECT s.id as student_id, c.course_name, tr.scheduled_day, tr.scheduled_start_time 
                                                      FROM tutor_requests tr 
                                                      JOIN students s ON tr.student_id = s.id 
                                                      JOIN courses c ON tr.course_id = c.id 
                                                      WHERE tr.id = :request_id");
                        $request_info->execute(['request_id' => $request_id]);
                        $request_data = $request_info->fetch(PDO::FETCH_ASSOC);
                        
                        if ($request_data) {
                            $notification_message = "Your tutor request for " . $request_data['course_name'] . " has been approved! Scheduled for " . $_POST['scheduled_day'] . " at " . $_POST['scheduled_start_time'] . ". Check your tutor sessions for the Teams link.";
                            
                            $stmt = $pdo->prepare("INSERT INTO notifications 
                                                  (user_id, type, message, is_read, created_at) 
                                                  VALUES (:student_id, 'tutor_approved', :message, 0, NOW())");
                            $stmt->execute([
                                'student_id' => $request_data['student_id'],
                                'message' => $notification_message
                            ]);
                            
                            // Also send a direct message to the student
                            $direct_message = "Hello, your tutor session for " . $request_data['course_name'] . " has been scheduled for " . $_POST['scheduled_day'] . " at " . $_POST['scheduled_start_time'] . ". Teams link: " . $teams_link;
                            
                            $stmt = $pdo->prepare("INSERT INTO direct_messages 
                                                  (sender_id, receiver_id, message, created_at, is_read) 
                                                  VALUES (:teacher_id, :student_id, :message, NOW(), 0)");
                            $stmt->execute([
                                'teacher_id' => $teacher_id,
                                'student_id' => $request_data['student_id'],
                                'message' => $direct_message
                            ]);
                        }
                        
                        $_SESSION['success'] = "Tutor request approved successfully!";
                        error_log("DEBUG: Request approved and scheduled");
                        break;
                        
                    case 'reject':
                        if (empty($_POST['rejection_reason'])) {
                            throw new Exception("Rejection reason is required.");
                        }
                        
                        $stmt = $pdo->prepare("UPDATE tutor_requests 
                                              SET status = 'rejected',
                                                  notes = :notes,
                                                  updated_at = NOW()
                                              WHERE id = :request_id");
                        
                        $stmt->execute([
                            'notes' => $_POST['rejection_reason'] ?? '',
                            'request_id' => $request_id
                        ]);
                        
                        // Send notification to student
                        $request_info = $pdo->prepare("SELECT s.id as student_id, c.course_name 
                                                      FROM tutor_requests tr 
                                                      JOIN students s ON tr.student_id = s.id 
                                                      JOIN courses c ON tr.course_id = c.id 
                                                      WHERE tr.id = :request_id");
                        $request_info->execute(['request_id' => $request_id]);
                        $request_data = $request_info->fetch(PDO::FETCH_ASSOC);
                        
                        if ($request_data) {
                            $notification_message = "Your tutor request for " . $request_data['course_name'] . " has been declined. Reason: " . ($_POST['rejection_reason'] ?? 'No reason provided');
                            
                            $stmt = $pdo->prepare("INSERT INTO notifications 
                                                  (user_id, type, message, is_read, created_at) 
                                                  VALUES (:student_id, 'tutor_rejected', :message, 0, NOW())");
                            $stmt->execute([
                                'student_id' => $request_data['student_id'],
                                'message' => $notification_message
                            ]);
                            
                            // Also send a direct message to the student
                            $direct_message = "Hello, your tutor request for " . $request_data['course_name'] . " has been declined. Reason: " . ($_POST['rejection_reason'] ?? 'No reason provided');
                            
                            $stmt = $pdo->prepare("INSERT INTO direct_messages 
                                                  (sender_id, receiver_id, message, created_at, is_read) 
                                                  VALUES (:teacher_id, :student_id, :message, NOW(), 0)");
                            $stmt->execute([
                                'teacher_id' => $teacher_id,
                                'student_id' => $request_data['student_id'],
                                'message' => $direct_message
                            ]);
                        }
                        
                        $_SESSION['success'] = "Tutor request rejected.";
                        error_log("DEBUG: Request rejected");
                        break;
                        
                    case 'complete':
                        $stmt = $pdo->prepare("UPDATE tutor_requests 
                                              SET status = 'completed',
                                                  updated_at = NOW()
                                              WHERE id = :request_id");
                        
                        $stmt->execute(['request_id' => $request_id]);
                        
                        // Send notification to student
                        $request_info = $pdo->prepare("SELECT s.id as student_id, c.course_name 
                                                      FROM tutor_requests tr 
                                                      JOIN students s ON tr.student_id = s.id 
                                                      JOIN courses c ON tr.course_id = c.id 
                                                      WHERE tr.id = :request_id");
                        $request_info->execute(['request_id' => $request_id]);
                        $request_data = $request_info->fetch(PDO::FETCH_ASSOC);
                        
                        if ($request_data) {
                            $notification_message = "Your tutor session for " . $request_data['course_name'] . " has been marked as completed.";
                            
                            $stmt = $pdo->prepare("INSERT INTO notifications 
                                                  (user_id, type, message, is_read, created_at) 
                                                  VALUES (:student_id, 'tutor_completed', :message, 0, NOW())");
                            $stmt->execute([
                                'student_id' => $request_data['student_id'],
                                'message' => $notification_message
                            ]);
                            
                            // Also send a direct message to the student
                            $direct_message = "Hello, your tutor session for " . $request_data['course_name'] . " has been marked as completed. Thank you for attending!";
                            
                            $stmt = $pdo->prepare("INSERT INTO direct_messages 
                                                  (sender_id, receiver_id, message, created_at, is_read) 
                                                  VALUES (:teacher_id, :student_id, :message, NOW(), 0)");
                            $stmt->execute([
                                'teacher_id' => $teacher_id,
                                'student_id' => $request_data['student_id'],
                                'message' => $direct_message
                            ]);
                        }
                        
                        $_SESSION['success'] = "Tutor session marked as completed.";
                        error_log("DEBUG: Request marked as completed");
                        break;
                }
                
                // Commit the transaction if everything succeeded
                $pdo->commit();
                
                header("Location: tutor-requests.php");
                exit;
                
            } catch (Exception $e) {
                // Rollback the transaction if any part failed
                $pdo->rollBack();
                error_log("DEBUG ERROR in transaction: " . $e->getMessage());
                $_SESSION['error'] = $e->getMessage();
                header("Location: tutor-requests.php");
                exit;
            }
            
        } catch (PDOException $e) {
            error_log("Error processing tutor request: " . $e->getMessage());
            $_SESSION['error'] = "Error processing request. Please try again.";
            header("Location: tutor-requests.php");
            exit;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tutor Requests - NovaTech FET College</title>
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
        .status-pending { background-color: #fef3c7; color: #d97706; }
        .status-approved { background-color: #d1fae5; color: #065f46; }
        .status-rejected { background-color: #fee2e2; color: #dc2626; }
        .status-completed { background-color: #dbeafe; color: #1e40af; }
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
                        <h3 class="font-semibold"><?php echo htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name']); ?></h3>
                        <p class="text-gold text-sm">Teacher</p>
                        <?php if (!empty($teacher['tutor_subjects'])): ?>
                            <p class="text-white text-xs mt-1">Subjects: <?php echo htmlspecialchars(str_replace(['[', ']', '"'], '', $teacher['tutor_subjects'])); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <nav class="space-y-2">
                <a href="teacher_dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-tachometer-alt mr-3"></i><span>Dashboard</span>
                </a>
                <a href="my-students.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'my-students.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-users mr-3"></i><span>My Students</span>
                </a>
                <a href="my-subjects.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'my-subjects.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-book mr-3"></i><span>My Subjects</span>
                </a>
				<a href="teacher-schedule.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'teacher-schedule.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-calendar-alt mr-3"></i><span>Timetable</span>
                </a>
                <a href="teacher-live-lessons.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'teacher-live-lessons.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-video mr-3"></i><span>Live Lessons</span>
                </a>
                <a href="assignments.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'assignments.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-check-square mr-3"></i><span>Assignments</span>
                </a>
				<a href="tutor-requests.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold">
                    <i class="fas fa-chalkboard-teacher mr-3"></i><span>Tutor Requests</span>
                </a>
                <a href="teacher-messages.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'teacher-messages.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                </a>
                <a href="teacher-settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'teacher-settings.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-cog mr-3"></i><span>Settings</span>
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
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars"></i></button>
                    <h1 class="text-xl font-bold text-navy">Tutor Requests</h1>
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

        <!-- Tutor Requests Content -->
        <main class="container mx-auto px-6 py-8">
            <?php if (isset($_SESSION['success'])): ?>
                <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6">
                    <?php echo htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?>
                </div>
            <?php endif; ?>

            <?php if (isset($_SESSION['error'])): ?>
                <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6">
                    <?php echo htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?>
                </div>
            <?php endif; ?>

            <!-- Debug Info (remove in production) -->
            <?php if (empty($teacher_subjects)): ?>
                <div class="bg-yellow-100 border border-yellow-400 text-yellow-700 px-4 py-3 rounded mb-6">
                    <strong>Notice:</strong> You are not assigned to any subjects in the system. 
                    <?php if (!empty($teacher['tutor_subjects'])): ?>
                        Your profile shows you teach: <?php echo htmlspecialchars(str_replace(['[', ']', '"'], '', $teacher['tutor_subjects'])); ?>
                    <?php endif; ?>
                    Please contact admin to be properly assigned to subjects.
                </div>
            <?php endif; ?>

            <!-- Stats Overview -->
            <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-blue-100 text-blue-600 mr-4">
                            <i class="fas fa-clock text-xl"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-600">Pending Requests</p>
                            <p class="text-2xl font-bold text-navy">
                                <?php echo count(array_filter($tutor_requests, function($req) { return $req['status'] === 'pending'; })); ?>
                            </p>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-green-100 text-green-600 mr-4">
                            <i class="fas fa-check text-xl"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-600">Approved</p>
                            <p class="text-2xl font-bold text-navy">
                                <?php echo count(array_filter($tutor_requests, function($req) { return $req['status'] === 'approved'; })); ?>
                            </p>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-red-100 text-red-600 mr-4">
                            <i class="fas fa-times text-xl"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-600">Rejected</p>
                            <p class="text-2xl font-bold text-navy">
                                <?php echo count(array_filter($tutor_requests, function($req) { return $req['status'] === 'rejected'; })); ?>
                            </p>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-purple-100 text-purple-600 mr-4">
                            <i class="fas fa-graduation-cap text-xl"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-600">Completed</p>
                            <p class="text-2xl font-bold text-navy">
                                <?php echo count(array_filter($tutor_requests, function($req) { return $req['status'] === 'completed'; })); ?>
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tutor Requests Table -->
            <div class="bg-white rounded-xl shadow-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-200">
                    <h2 class="text-xl font-bold text-navy">My Tutor Requests</h2>
                    <p class="text-gray-600 text-sm">Requests from students specifically assigned to you</p>
                    <?php if (!empty($teacher_subjects)): ?>
                        <p class="text-gray-500 text-sm mt-1">Your assigned subjects: 
                            <?php echo implode(', ', array_column($teacher_subjects, 'course_name')); ?>
                        </p>
                    <?php elseif (!empty($teacher['tutor_subjects'])): ?>
                        <p class="text-gray-500 text-sm mt-1">Your profile subjects: 
                            <?php echo htmlspecialchars(str_replace(['[', ']', '"'], '', $teacher['tutor_subjects'])); ?>
                        </p>
                    <?php endif; ?>
                </div>

                <?php if (empty($tutor_requests)): ?>
                    <div class="p-8 text-center">
                        <i class="fas fa-inbox text-4xl text-gray-400 mb-4"></i>
                        <h3 class="text-lg font-medium text-gray-900 mb-2">No Tutor Requests</h3>
                        <p class="text-gray-500">
                            You don't have any tutor requests assigned to you yet.
                        </p>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Student</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Subject</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Preferred Time</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Topics</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Requested</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <?php foreach ($tutor_requests as $request): ?>
                                <tr class="hover:bg-gray-50">
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm font-medium text-gray-900">
                                            <?php echo htmlspecialchars($request['first_name'] . ' ' . $request['surname']); ?>
                                        </div>
                                        <div class="text-sm text-gray-500">
                                            <?php echo htmlspecialchars($request['student_email']); ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-900"><?php echo htmlspecialchars($request['course_name']); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-900">
                                            <?php 
                                            $days = json_decode($request['preferred_days'] ?? '[]', true);
                                            echo !empty($days) ? implode(', ', $days) : 'Any day';
                                            ?>
                                        </div>
                                        <div class="text-sm text-gray-500">
                                            <?php echo htmlspecialchars($request['preferred_times'] ?? 'Any time'); ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="text-sm text-gray-900 max-w-xs truncate">
                                            <?php echo htmlspecialchars($request['specific_topics'] ?: 'General help'); ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full status-<?php echo $request['status']; ?>">
                                            <?php echo ucfirst($request['status']); ?>
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                        <?php echo date('M j, Y', strtotime($request['created_at'])); ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <?php if ($request['status'] === 'pending'): ?>
                                            <button onclick="openApproveModal(<?php echo $request['id']; ?>)" 
                                                    class="text-green-600 hover:text-green-900 mr-3">
                                                <i class="fas fa-check"></i> Approve
                                            </button>
                                            <button onclick="openRejectModal(<?php echo $request['id']; ?>)" 
                                                    class="text-red-600 hover:text-red-900">
                                                <i class="fas fa-times"></i> Reject
                                            </button>
                                        <?php elseif ($request['status'] === 'approved'): ?>
                                            <?php if ($request['teams_link']): ?>
                                                <a href="<?php echo htmlspecialchars($request['teams_link']); ?>" 
                                                   target="_blank" 
                                                   class="text-blue-600 hover:text-blue-900 mr-3">
                                                    <i class="fas fa-video"></i> Join Session
                                                </a>
                                            <?php endif; ?>
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="request_id" value="<?php echo $request['id']; ?>">
                                                <input type="hidden" name="action" value="complete">
                                                <button type="submit" 
                                                        class="text-purple-600 hover:text-purple-900"
                                                        onclick="return confirm('Mark this session as completed?')">
                                                    <i class="fas fa-graduation-cap"></i> Complete
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="text-gray-400">No actions</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <!-- Approve Modal -->
    <div id="approveModal" class="fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full hidden">
        <div class="relative top-20 mx-auto p-5 border w-96 shadow-lg rounded-md bg-white">
            <form method="POST">
                <input type="hidden" name="request_id" id="approveRequestId">
                <input type="hidden" name="action" value="approve">
                
                <div class="mt-3">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Schedule Tutor Session</h3>
                    
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Day *</label>
                        <select name="scheduled_day" required class="w-full px-3 py-2 border border-gray-300 rounded-md">
                            <option value="">Select day</option>
                            <option value="Monday">Monday</option>
                            <option value="Tuesday">Tuesday</option>
                            <option value="Wednesday">Wednesday</option>
                            <option value="Thursday">Thursday</option>
                            <option value="Friday">Friday</option>
                            <option value="Saturday">Saturday</option>
                            <option value="Sunday">Sunday</option>
                        </select>
                    </div>
                    
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Start Time *</label>
                        <input type="time" name="scheduled_start_time" required 
                               class="w-full px-3 py-2 border border-gray-300 rounded-md">
                    </div>
                    
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-2">End Time *</label>
                        <input type="time" name="scheduled_end_time" required 
                               class="w-full px-3 py-2 border border-gray-300 rounded-md">
                    </div>
                    
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Notes (Optional)</label>
                        <textarea name="notes" rows="3" 
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md"
                                  placeholder="Any additional notes for the student..."></textarea>
                    </div>
                    
                    <div class="flex items-center justify-between mt-4">
                        <button type="button" onclick="closeApproveModal()" 
                                class="px-4 py-2 bg-gray-300 text-gray-700 rounded-md hover:bg-gray-400">
                            Cancel
                        </button>
                        <button type="submit" 
                                class="px-4 py-2 bg-green-600 text-white rounded-md hover:bg-green-700">
                            Schedule Session
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Reject Modal -->
    <div id="rejectModal" class="fixed inset-0 bg-gray-600 bg-opacity-50 overflow-y-auto h-full w-full hidden">
        <div class="relative top-20 mx-auto p-5 border w-96 shadow-lg rounded-md bg-white">
            <form method="POST">
                <input type="hidden" name="request_id" id="rejectRequestId">
                <input type="hidden" name="action" value="reject">
                
                <div class="mt-3">
                    <h3 class="text-lg font-medium text-gray-900 mb-4">Reject Tutor Request</h3>
                    
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Reason for Rejection *</label>
                        <textarea name="rejection_reason" rows="3" required
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md"
                                  placeholder="Please provide a reason for rejecting this request..."></textarea>
                    </div>
                    
                    <div class="flex items-center justify-between mt-4">
                        <button type="button" onclick="closeRejectModal()" 
                                class="px-4 py-2 bg-gray-300 text-gray-700 rounded-md hover:bg-gray-400">
                            Cancel
                        </button>
                        <button type="submit" 
                                class="px-4 py-2 bg-red-600 text-white rounded-md hover:bg-red-700">
                            Reject Request
                        </button>
                    </div>
                </div>
            </form>
        </div>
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

        // Modal functions
        function openApproveModal(requestId) {
            document.getElementById('approveRequestId').value = requestId;
            document.getElementById('approveModal').classList.remove('hidden');
        }

        function closeApproveModal() {
            document.getElementById('approveModal').classList.add('hidden');
        }

        function openRejectModal(requestId) {
            document.getElementById('rejectRequestId').value = requestId;
            document.getElementById('rejectModal').classList.remove('hidden');
        }

        function closeRejectModal() {
            document.getElementById('rejectModal').classList.add('hidden');
        }

        // Close modals when clicking outside
        window.onclick = function(event) {
            const approveModal = document.getElementById('approveModal');
            const rejectModal = document.getElementById('rejectModal');
            
            if (event.target === approveModal) {
                closeApproveModal();
            }
            if (event.target === rejectModal) {
                closeRejectModal();
            }
        }
    </script>
</body>
</html>