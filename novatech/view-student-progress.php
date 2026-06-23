<?php
session_start();

// Redirect to login if not authenticated or not a teacher
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

// Database connection
include(__DIR__ . "/includes/db.php");

date_default_timezone_set('UTC');

// Fetch teacher info from database using session
$teacher_id = $_SESSION['user_id'];

try {
    $stmt = $pdo->prepare("SELECT id, first_name, last_name, email FROM users WHERE id = ? AND role = 'teacher' LIMIT 1");
    $stmt->execute([$teacher_id]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$teacher) {
        header("Location: logout.php");
        exit;
    }
    
    $teacher_name = htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name']);
    $initials = strtoupper(substr($teacher['first_name'], 0, 1) . substr($teacher['last_name'], 0, 1));
    
} catch (PDOException $e) {
    error_log("Error fetching teacher data: " . $e->getMessage());
    header("Location: logout.php");
    exit;
}

// Get student ID from URL parameter
$student_id = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
if (!$student_id) {
    header("Location: manage-students.php");
    exit;
}

// Verify that this student is assigned to the teacher
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM student_teacher_assignments 
        WHERE student_id = ? AND teacher_id = ?
    ");
    $stmt->execute([$student_id, $teacher_id]);
    $is_assigned = $stmt->fetchColumn();
    
    if (!$is_assigned) {
        header("Location: manage-students.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Error verifying student assignment: " . $e->getMessage());
    header("Location: manage-students.php");
    exit;
}

// Fetch student details
$student = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            s.id,
            s.first_name,
            s.surname,
            s.email,
            s.phone,
            s.package_selected,
            s.subscription_status,
            s.created_at as enrollment_date
        FROM students s
        WHERE s.id = ?
    ");
    $stmt->execute([$student_id]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$student) {
        header("Location: manage-students.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching student details: " . $e->getMessage());
    header("Location: manage-students.php");
    exit;
}

// Fetch student's subjects and progress
$subjects_progress = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            c.id as course_id,
            c.course_name,
            e.progress,
            e.target_progress,
            e.lessons_remaining,
            (SELECT COUNT(*) FROM course_content WHERE course_id = c.id) as total_lessons,
            (SELECT COUNT(*) FROM course_content WHERE course_id = c.id) - e.lessons_remaining as completed_lessons
        FROM courses c
        JOIN student_teacher_assignments sta ON c.id = sta.course_id
        LEFT JOIN enrollments e ON c.id = e.course_id AND e.user_id = ?
        WHERE sta.student_id = ? AND sta.teacher_id = ?
        ORDER BY c.course_name
    ");
    $stmt->execute([$student_id, $student_id, $teacher_id]);
    $subjects_progress = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching student progress: " . $e->getMessage());
}

// Fetch mock exam results
$mock_exam_results = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            me.id as exam_id,
            me.title as exam_name,
            c.course_name,
            mea.score,
            mea.completed_at,
            me.duration,
            me.marking_type
        FROM mock_exams me
        JOIN courses c ON me.course_id = c.id
        JOIN mock_exam_attempts mea ON me.id = mea.exam_id
        WHERE mea.user_id = ?
        AND me.course_id IN (
            SELECT course_id FROM student_teacher_assignments 
            WHERE student_id = ? AND teacher_id = ?
        )
        ORDER BY mea.completed_at DESC
        LIMIT 10
    ");
    $stmt->execute([$student_id, $student_id, $teacher_id]);
    $mock_exam_results = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching mock exam results: " . $e->getMessage());
}

// Fetch assignment submissions
$assignment_submissions = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            cc.id as content_id,
            cc.title as assignment_title,
            c.course_name,
            qa.submitted_at,
            qa.mcq_score,
            qa.short_answer_score,
            qa.total_score,
            qa.status
        FROM course_content cc
        JOIN courses c ON cc.course_id = c.id
        LEFT JOIN quiz_attempts qa ON cc.id = qa.quiz_id AND qa.student_id = ?
        WHERE cc.content_type IN ('quiz', 'assignment')
        AND c.id IN (
            SELECT course_id FROM student_teacher_assignments 
            WHERE student_id = ? AND teacher_id = ?
        )
        AND qa.submitted_at IS NOT NULL
        ORDER BY qa.submitted_at DESC
        LIMIT 10
    ");
    $stmt->execute([$student_id, $student_id, $teacher_id]);
    $assignment_submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching assignment submissions: " . $e->getMessage());
}

// Fetch recent activity
$recent_activity = [];
try {
    $stmt = $pdo->prepare("
        (SELECT 
            'message' as type,
            dm.message as description,
            dm.created_at,
            CONCAT('Message: ', SUBSTRING(dm.message, 1, 50)) as title
         FROM direct_messages dm
         WHERE (dm.sender_id = ? AND dm.receiver_id = ?) 
            OR (dm.receiver_id = ? AND dm.sender_id = ?)
         ORDER BY dm.created_at DESC
         LIMIT 5)
         
        UNION ALL
         
        (SELECT 
            'exam' as type,
            CONCAT('Mock exam: ', me.title) as description,
            mea.completed_at as created_at,
            CONCAT('Mock Exam: ', me.title, ' - Score: ', mea.score, '%') as title
         FROM mock_exam_attempts mea
         JOIN mock_exams me ON mea.exam_id = me.id
         WHERE mea.user_id = ?
         ORDER BY mea.completed_at DESC
         LIMIT 5)
         
        UNION ALL
         
        (SELECT 
            'assignment' as type,
            CONCAT('Assignment: ', cc.title) as description,
            qa.submitted_at as created_at,
            CONCAT('Assignment: ', cc.title, ' - Score: ', COALESCE(qa.total_score, 0), '%') as title
         FROM quiz_attempts qa
         JOIN course_content cc ON qa.quiz_id = cc.id
         WHERE qa.student_id = ?
         ORDER BY qa.submitted_at DESC
         LIMIT 5)
         
        ORDER BY created_at DESC
        LIMIT 10
    ");
    $stmt->execute([$student_id, $teacher_id, $student_id, $teacher_id, $student_id, $student_id]);
    $recent_activity = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching recent activity: " . $e->getMessage());
}

// Calculate overall statistics
$total_subjects = count($subjects_progress);
$completed_subjects = count(array_filter($subjects_progress, function($sp) { 
    return $sp['progress'] >= $sp['target_progress']; 
}));
$average_progress = $total_subjects > 0 ? round(array_sum(array_column($subjects_progress, 'progress')) / $total_subjects, 1) : 0;
$total_lessons = array_sum(array_column($subjects_progress, 'total_lessons'));
$completed_lessons = array_sum(array_column($subjects_progress, 'completed_lessons'));
$average_exam_score = count($mock_exam_results) > 0 ? round(array_sum(array_column($mock_exam_results, 'score')) / count($mock_exam_results), 1) : 0;

// Fetch notifications for the teacher
$notifications = [];
try {
    $stmt = $pdo->prepare("
        SELECT id, type, message, is_read, created_at 
        FROM notifications 
        WHERE user_id = ? 
        ORDER BY created_at DESC 
        LIMIT 10
    ");
    $stmt->execute([$teacher_id]);
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching notifications for teacher $teacher_id: " . $e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($student['first_name'] . ' ' . $student['surname']); ?> - Progress - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
        .notification-dot { 
            position: absolute; 
            top: -5px; 
            right: -5px; 
            width: 12px; 
            height: 12px; 
            background-color: #ef4444; 
            border-radius: 50%; 
        }
        .progress-bar { transition: width 1s ease-in-out; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
    </style>
</head>
<body class="bg-beige">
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
                        <h3 class="font-semibold"><?php echo htmlspecialchars($teacher_name); ?></h3>
                        <p class="text-gold text-sm">Teacher</p>
                    </div>
                </div>
            </div>
            <nav class="space-y-2">
                <a href="teacher-dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'teacher-dashboard.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-tachometer-alt mr-3"></i><span>Dashboard</span>
                </a>
                <a href="my-students.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold <?php echo basename($_SERVER['PHP_SELF']) == 'my-students.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-users mr-3"></i><span>My Students</span>
                </a>
				<a href="my-subjects.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'my-subjects.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-book mr-3"></i><span>My Subjects</span>
                </a>
                <a href="teacher-schedule.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'teacher-schedule.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-calendar mr-3"></i><span>Schedule</span>
                </a>
                <a href="teacher-live-lessons.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'teacher-live-lessons.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-video mr-3"></i><span>Live Lessons</span>
                </a>
				<a href="teacher-assignments.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white <?php echo basename($_SERVER['PHP_SELF']) == 'teacher-assignments.php' ? 'border-b-2 border-gold' : ''; ?>">
                    <i class="fas fa-check-square mr-3"></i><span>Assignments</span>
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
        <header class="bg-white shadow-md">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars text-xl"></i></button>
                    <div class="flex items-center space-x-4">
                        <a href="my-students.php" class="text-gold hover:text-yellow-600 transition">
                            <i class="fas fa-arrow-left mr-2"></i>Back to Students
                        </a>
                        <h1 class="text-xl font-bold text-navy">
                            <?php echo htmlspecialchars($student['first_name'] . ' ' . $student['surname']); ?> - Progress
                        </h1>
                    </div>
                    <div class="flex items-center space-x-4">
                        <div class="relative">
                            <button id="notificationButton" class="text-navy relative">
                                <i class="fas fa-bell"></i>
                                <span id="notificationDot" class="notification-dot <?php echo hasUnreadNotifications($notifications) ? '' : 'hidden'; ?>"></span>
                            </button>
                            <!-- Notification Dropdown -->
                            <div id="notificationDropdown" class="hidden absolute right-0 mt-2 w-80 bg-white rounded-lg shadow-lg z-50 max-h-96 overflow-y-auto">
                                <div class="p-4 border-b">
                                    <h3 class="text-lg font-semibold text-navy">Notifications</h3>
                                </div>
                                <div id="notificationList" class="divide-y">
                                    <!-- Notifications will be injected here -->
                                </div>
                                <div class="p-4 border-t text-center">
                                    <a href="teacher-notifications.php" class="text-gold hover:underline text-sm">View All Notifications</a>
                                </div>
                            </div>
                        </div>
                        <div class="hidden md:flex items-center">
                            <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                            </div>
                            <span class="text-navy font-medium"><?php echo htmlspecialchars($teacher_name); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Student Progress Content -->
        <main class="container mx-auto px-6 py-8">
            <!-- Student Overview -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8 dashboard-card">
                <div class="flex flex-col md:flex-row items-start md:items-center justify-between mb-6">
                    <div class="flex items-center mb-4 md:mb-0">
                        <div class="w-16 h-16 bg-gradient-to-r from-blue-500 to-purple-600 rounded-full flex items-center justify-center mr-4">
                            <span class="text-white font-bold text-lg">
                                <?php echo strtoupper(substr($student['first_name'], 0, 1) . substr($student['surname'], 0, 1)); ?>
                            </span>
                        </div>
                        <div>
                            <h2 class="text-2xl font-bold text-navy"><?php echo htmlspecialchars($student['first_name'] . ' ' . $student['surname']); ?></h2>
                            <div class="flex flex-wrap gap-4 mt-2">
                                <span class="text-sm text-gray-600">
                                    <i class="fas fa-envelope mr-1"></i><?php echo htmlspecialchars($student['email']); ?>
                                </span>
                                <?php if ($student['phone']): ?>
                                <span class="text-sm text-gray-600">
                                    <i class="fas fa-phone mr-1"></i><?php echo htmlspecialchars($student['phone']); ?>
                                </span>
                                <?php endif; ?>
                                <span class="text-sm font-medium px-3 py-1 rounded-full 
                                    <?php echo $student['package_selected'] === 'Premium' ? 'bg-purple-100 text-purple-800' : 
                                           ($student['package_selected'] === 'Standard' ? 'bg-blue-100 text-blue-800' : 'bg-gray-100 text-gray-800'); ?>">
                                    <?php echo htmlspecialchars($student['package_selected']); ?> Package
                                </span>
                            </div>
                        </div>
                    </div>
                    <div class="flex space-x-3">
                        <a href="teacher-messages.php?to=<?php echo $student['id']; ?>&type=student" 
                           class="bg-blue-600 text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition flex items-center">
                            <i class="fas fa-envelope mr-2"></i>Send Message
                        </a>
                    </div>
                </div>

                <!-- Quick Stats -->
                <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                    <div class="bg-blue-50 rounded-lg p-4 text-center">
                        <div class="text-2xl font-bold text-blue-600"><?php echo $total_subjects; ?></div>
                        <div class="text-sm text-blue-800">Subjects</div>
                    </div>
                    <div class="bg-green-50 rounded-lg p-4 text-center">
                        <div class="text-2xl font-bold text-green-600"><?php echo $average_progress; ?>%</div>
                        <div class="text-sm text-green-800">Avg Progress</div>
                    </div>
                    <div class="bg-purple-50 rounded-lg p-4 text-center">
                        <div class="text-2xl font-bold text-purple-600"><?php echo $completed_lessons; ?>/<?php echo $total_lessons; ?></div>
                        <div class="text-sm text-purple-800">Lessons Completed</div>
                    </div>
                    <div class="bg-orange-50 rounded-lg p-4 text-center">
                        <div class="text-2xl font-bold text-orange-600"><?php echo $average_exam_score; ?>%</div>
                        <div class="text-sm text-orange-800">Avg Exam Score</div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <!-- Left Column - Subject Progress -->
                <div class="lg:col-span-2 space-y-8">
                    <!-- Subject Progress -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h3 class="text-xl font-bold text-navy mb-6">Subject Progress</h3>
                        <div class="space-y-6">
                            <?php if (empty($subjects_progress)): ?>
                                <p class="text-gray-600 text-center py-4">No subject progress data available.</p>
                            <?php else: ?>
                                <?php foreach ($subjects_progress as $subject): ?>
                                    <div class="border border-gray-200 rounded-lg p-4">
                                        <div class="flex justify-between items-center mb-3">
                                            <h4 class="font-semibold text-navy"><?php echo htmlspecialchars($subject['course_name']); ?></h4>
                                            <span class="text-sm font-medium <?php echo $subject['progress'] >= $subject['target_progress'] ? 'text-green-600' : 'text-orange-600'; ?>">
                                                <?php echo $subject['progress']; ?>% Complete
                                            </span>
                                        </div>
                                        <div class="w-full bg-gray-200 rounded-full h-3 mb-2">
                                            <div class="bg-gold h-3 rounded-full progress-bar" style="width: <?php echo $subject['progress']; ?>%"></div>
                                        </div>
                                        <div class="flex justify-between text-sm text-gray-600">
                                            <span><?php echo $subject['completed_lessons']; ?>/<?php echo $subject['total_lessons']; ?> lessons</span>
                                            <span>Target: <?php echo $subject['target_progress']; ?>%</span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Mock Exam Results -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h3 class="text-xl font-bold text-navy mb-6">Mock Exam Results</h3>
                        <?php if (empty($mock_exam_results)): ?>
                            <p class="text-gray-600 text-center py-4">No mock exam results available.</p>
                        <?php else: ?>
                            <div class="space-y-4">
                                <?php foreach ($mock_exam_results as $exam): ?>
                                    <div class="border border-gray-200 rounded-lg p-4">
                                        <div class="flex justify-between items-start mb-2">
                                            <div>
                                                <h4 class="font-semibold text-navy"><?php echo htmlspecialchars($exam['exam_name']); ?></h4>
                                                <p class="text-sm text-gray-600"><?php echo htmlspecialchars($exam['course_name']); ?></p>
                                            </div>
                                            <span class="text-lg font-bold <?php echo $exam['score'] >= 70 ? 'text-green-600' : ($exam['score'] >= 50 ? 'text-orange-600' : 'text-red-600'); ?>">
                                                <?php echo $exam['score']; ?>%
                                            </span>
                                        </div>
                                        <div class="flex justify-between text-sm text-gray-600">
                                            <span>Completed: <?php echo date('M j, Y', strtotime($exam['completed_at'])); ?></span>
                                            <span>Duration: <?php echo $exam['duration']; ?> mins</span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Right Column - Activity and Analytics -->
                <div class="space-y-8">
                    <!-- Recent Activity -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h3 class="text-xl font-bold text-navy mb-6">Recent Activity</h3>
                        <?php if (empty($recent_activity)): ?>
                            <p class="text-gray-600 text-center py-4">No recent activity.</p>
                        <?php else: ?>
                            <div class="space-y-4">
                                <?php foreach ($recent_activity as $activity): ?>
                                    <div class="flex items-start space-x-3">
                                        <div class="w-8 h-8 rounded-full flex items-center justify-center mt-1 
                                            <?php echo $activity['type'] === 'message' ? 'bg-blue-100 text-blue-600' : 
                                                   ($activity['type'] === 'exam' ? 'bg-green-100 text-green-600' : 'bg-purple-100 text-purple-600'); ?>">
                                            <i class="fas fa-<?php echo $activity['type'] === 'message' ? 'envelope' : ($activity['type'] === 'exam' ? 'clipboard-check' : 'file-alt'); ?> text-sm"></i>
                                        </div>
                                        <div class="flex-1">
                                            <p class="text-sm text-gray-800"><?php echo htmlspecialchars($activity['title']); ?></p>
                                            <p class="text-xs text-gray-500"><?php echo time_elapsed_string($activity['created_at']); ?></p>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Progress Chart -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h3 class="text-xl font-bold text-navy mb-6">Progress Overview</h3>
                        <canvas id="progressChart" width="100%" height="200"></canvas>
                    </div>

                    <!-- Assignment Submissions -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h3 class="text-xl font-bold text-navy mb-6">Recent Assignments</h3>
                        <?php if (empty($assignment_submissions)): ?>
                            <p class="text-gray-600 text-center py-4">No assignment submissions.</p>
                        <?php else: ?>
                            <div class="space-y-3">
                                <?php foreach ($assignment_submissions as $assignment): ?>
                                    <div class="flex justify-between items-center p-3 bg-gray-50 rounded-lg">
                                        <div>
                                            <h4 class="font-medium text-navy text-sm"><?php echo htmlspecialchars($assignment['assignment_title']); ?></h4>
                                            <p class="text-xs text-gray-600"><?php echo htmlspecialchars($assignment['course_name']); ?></p>
                                        </div>
                                        <span class="text-sm font-medium <?php echo $assignment['total_score'] >= 70 ? 'text-green-600' : ($assignment['total_score'] >= 50 ? 'text-orange-600' : 'text-red-600'); ?>">
                                            <?php echo $assignment['total_score'] ?? 0; ?>%
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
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
        
        menuButton?.addEventListener('click', () => {
            sidebar.classList.add('active');
            overlay.classList.add('active');
        });
        
        closeSidebar?.addEventListener('click', () => {
            sidebar.classList.remove('active');
            overlay.classList.remove('active');
        });
        
        overlay?.addEventListener('click', () => {
            sidebar.classList.remove('active');
            overlay.classList.remove('active');
        });

        // Animate progress bars
        document.querySelectorAll('.progress-bar').forEach(bar => {
            const width = bar.style.width;
            bar.style.width = '0';
            setTimeout(() => {
                bar.style.width = width;
            }, 500);
        });

        // Progress Chart
        <?php if (!empty($subjects_progress)): ?>
        const ctx = document.getElementById('progressChart').getContext('2d');
        const progressChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels: [<?php echo "'" . implode("', '", array_column($subjects_progress, 'course_name')) . "'"; ?>],
                datasets: [{
                    label: 'Current Progress',
                    data: [<?php echo implode(', ', array_column($subjects_progress, 'progress')); ?>],
                    backgroundColor: '#fbbf24',
                    borderColor: '#f59e0b',
                    borderWidth: 1
                }, {
                    label: 'Target Progress',
                    data: [<?php echo implode(', ', array_column($subjects_progress, 'target_progress')); ?>],
                    backgroundColor: '#1e3a8a',
                    borderColor: '#1e40af',
                    borderWidth: 1
                }]
            },
            options: {
                responsive: true,
                scales: {
                    y: {
                        beginAtZero: true,
                        max: 100,
                        ticks: { callback: function(value) { return value + '%'; } }
                    }
                }
            }
        });
        <?php endif; ?>

        // Notification handling
        const notificationButton = document.getElementById('notificationButton');
        const notificationDropdown = document.getElementById('notificationDropdown');
        const notificationList = document.getElementById('notificationList');
        const notificationDot = document.getElementById('notificationDot');

        notificationButton?.addEventListener('click', () => {
            notificationDropdown.classList.toggle('hidden');
            if (!notificationDropdown.classList.contains('hidden')) {
                markNotificationsAsRead();
            }
        });

        function fetchNotifications() {
            fetch('teacher_notifications_api.php')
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
                                        <p class="text-xs text-gray-500">${new Date(notification.created_at).toLocaleString()}</p>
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
                message: 'envelope',
                student: 'user-graduate'
            };
            return icons[type] || 'bell';
        }

        function getNotificationColor(type) {
            const colors = {
                general: 'gray-600',
                assignment: 'blue-600',
                live_lesson: 'green-600',
                exam: 'purple-600',
                message: 'yellow-600',
                student: 'indigo-600'
            };
            return colors[type] || 'gray-600';
        }

        function markNotificationsAsRead() {
            fetch('teacher_mark_notifications_read.php', {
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

        // Initial fetch and periodic updates
        fetchNotifications();
        setInterval(fetchNotifications, 30000);

        // Close dropdown when clicking outside
        document.addEventListener('click', (event) => {
            if (notificationButton && notificationDropdown && 
                !notificationButton.contains(event.target) && !notificationDropdown.contains(event.target)) {
                notificationDropdown.classList.add('hidden');
            }
        });
    </script>
</body>
</html>

<?php
// Helper function to check for unread notifications
function hasUnreadNotifications($notifications) {
    foreach ($notifications as $notification) {
        if (!$notification['is_read']) {
            return true;
        }
    }
    return false;
}

// Helper function to format time elapsed
function time_elapsed_string($datetime, $full = false) {
    $now = new DateTime;
    $ago = new DateTime($datetime);
    $diff = $now->diff($ago);

    $diff->w = floor($diff->d / 7);
    $diff->d -= $diff->w * 7;

    $string = array(
        'y' => 'year',
        'm' => 'month',
        'w' => 'week',
        'd' => 'day',
        'h' => 'hour',
        'i' => 'minute',
        's' => 'second',
    );
    foreach ($string as $k => &$v) {
        if ($diff->$k) {
            $v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : '');
        } else {
            unset($string[$k]);
        }
    }

    if (!$full) $string = array_slice($string, 0, 1);
    return $string ? implode(', ', $string) . ' ago' : 'just now';
}
?>