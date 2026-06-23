<?php
session_start();

// Redirect to login if not authenticated or not a teacher
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

// Database connection
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "novatech_db";

$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Set timezone
date_default_timezone_set('Africa/Johannesburg');

// Helper function for deadline urgency
function getDeadlineUrgency($deadline) {
    // Return default "no deadline" state if deadline is empty
    if (!$deadline) {
        return [
            'status' => 'no_deadline', 
            'class' => 'bg-gray-100 border-gray-300 text-gray-700', 
            'badge_class' => 'bg-gray-400',
            'icon' => 'calendar', 
            'message' => 'No deadline',
            'priority' => 0
        ];
    }
    
    $now = new DateTime();
    $deadlineDate = new DateTime($deadline);
    $diff = $now->diff($deadlineDate);
    
    $hoursRemaining = ($diff->days * 24) + $diff->h;
    
    if ($deadlineDate < $now) {
        return [
            'status' => 'overdue', 
            'class' => 'bg-red-100 border-red-500 text-red-800', 
            'badge_class' => 'bg-red-500',
            'icon' => 'exclamation-triangle', 
            'message' => 'OVERDUE',
            'priority' => 4
        ];
    } elseif ($hoursRemaining <= 24) {
        return [
            'status' => 'critical', 
            'class' => 'bg-orange-100 border-orange-500 text-orange-800', 
            'badge_class' => 'bg-orange-500',
            'icon' => 'exclamation-circle', 
            'message' => $hoursRemaining . 'h left',
            'priority' => 3
        ];
    } elseif ($hoursRemaining <= 72) {
        return [
            'status' => 'warning', 
            'class' => 'bg-yellow-100 border-yellow-500 text-yellow-800', 
            'badge_class' => 'bg-yellow-500',
            'icon' => 'clock', 
            'message' => $diff->days . 'd ' . $diff->h . 'h',
            'priority' => 2
        ];
    } else {
        return [
            'status' => 'ok', 
            'class' => 'bg-green-100 border-green-500 text-green-800', 
            'badge_class' => 'bg-green-500',
            'icon' => 'check-circle', 
            'message' => $diff->days . ' days',
            'priority' => 1
        ];
    }
}

// Helper function to check for unread notifications
function hasUnreadNotifications($notifications) {
    foreach ($notifications as $notification) {
        if (!$notification['is_read']) {
            return true;
        }
    }
    return false;
}

// Fetch teacher info
$teacher_id = $_SESSION['user_id'];
$teacher_result = $conn->query("SELECT first_name, last_name, email, tutor_subjects FROM users WHERE id = $teacher_id AND role = 'teacher' LIMIT 1");
if (!$teacher_result || $teacher_result->num_rows === 0) {
    header("Location: logout.php");
    exit;
}
$teacher = $teacher_result->fetch_assoc();
$teacher_name = htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name']);
$initials = strtoupper(substr($teacher['first_name'], 0, 1) . substr($teacher['last_name'], 0, 1));

// Fetch pending tutor requests count
$pending_tutor_requests_count = 0;
$tutor_request_result = $conn->query("
    SELECT COUNT(*) as pending_count 
    FROM tutor_requests 
    WHERE assigned_tutor_id = $teacher_id 
    AND status = 'pending'
");
if ($tutor_request_result && $tutor_request_result->num_rows > 0) {
    $pending_data = $tutor_request_result->fetch_assoc();
    $pending_tutor_requests_count = $pending_data['pending_count'];
}

// Fetch notifications for the teacher
$notifications = [];
$notification_result = $conn->query("
    SELECT id, type, message, is_read, created_at 
    FROM notifications 
    WHERE user_id = $teacher_id 
    ORDER BY created_at DESC 
    LIMIT 10
");
if ($notification_result) {
    $notifications = $notification_result->fetch_all(MYSQLI_ASSOC);
}

// Fetch assigned students and their courses (same as teacher-schedule.php)
$assigned_courses = [];
$course_query = "
    SELECT DISTINCT c.id as course_id, c.course_name 
    FROM student_teacher_assignments sta 
    JOIN courses c ON sta.course_id = c.id 
    WHERE sta.teacher_id = $teacher_id
";
$course_result = $conn->query($course_query);
if ($course_result) {
    while ($row = $course_result->fetch_assoc()) {
        $assigned_courses[] = $row;
    }
}

// Fetch teacher's timetable (lectures only) - same as teacher-schedule.php
$teacher_schedule = [];
if (!empty($assigned_courses)) {
    $course_ids = array_column($assigned_courses, 'course_id');
    $course_ids_str = implode(',', $course_ids);
    
    $schedule_query = "
        SELECT s.course_id, s.course_name, s.day_of_week, s.start_time, s.end_time, 
               s.event_type, s.teams_link, 'fixed' AS event_source,
               GROUP_CONCAT(DISTINCT sta.student_id) as student_ids,
               COUNT(DISTINCT sta.student_id) as student_count
        FROM schedules s
        LEFT JOIN student_teacher_assignments sta ON s.course_id = sta.course_id AND sta.teacher_id = $teacher_id
        WHERE s.course_id IN ($course_ids_str) AND s.event_type = 'lecture'
        GROUP BY s.id, s.course_id, s.day_of_week, s.start_time, s.end_time
        ORDER BY FIELD(s.day_of_week, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), s.start_time
    ";
    
    $schedule_result = $conn->query($schedule_query);
    if ($schedule_result) {
        while ($row = $schedule_result->fetch_assoc()) {
            $teacher_schedule[] = $row;
        }
    }
}

// Fetch tutor sessions - same as teacher-schedule.php
$tutor_sessions = [];
$tutor_query = "
    SELECT tr.course_id, c.course_name, tr.scheduled_day as day_of_week, 
           tr.scheduled_start_time as start_time, tr.scheduled_end_time as end_time,
           'tutor' as event_type, tr.teams_link, 'tutor' AS event_source,
           s.first_name, s.surname, tr.specific_topics, tr.learning_goals
    FROM tutor_requests tr
    JOIN courses c ON tr.course_id = c.id
    JOIN students s ON tr.student_id = s.id
    WHERE tr.assigned_tutor_id = $teacher_id AND tr.status = 'approved'
    ORDER BY FIELD(tr.scheduled_day, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), tr.scheduled_start_time
";
$tutor_result = $conn->query($tutor_query);
if ($tutor_result) {
    while ($row = $tutor_result->fetch_assoc()) {
        $tutor_sessions[] = $row;
    }
}

// Combine schedules - same as teacher-schedule.php
$full_schedule = array_merge($teacher_schedule, $tutor_sessions);

// Sort the combined schedule - same as teacher-schedule.php
usort($full_schedule, function($a, $b) {
    $days_order = ['Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3, 'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6, 'Sunday' => 7];
    $day_compare = $days_order[$a['day_of_week']] - $days_order[$b['day_of_week']];
    if ($day_compare !== 0) return $day_compare;
    return strtotime($a['start_time']) - strtotime($b['start_time']);
});

// Get upcoming classes for this week (same logic as teacher-schedule.php)
$today = date('l');
$upcoming_classes = array_filter($full_schedule, function($event) use ($today) {
    $event_day_index = array_search($event['day_of_week'], ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']);
    $today_index = array_search($today, ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']);
    return $event_day_index >= $today_index;
});

// Function to get pastel color for course (same as teacher-schedule.php)
function getCourseColor($course_name, $event_source) {
    if ($event_source === 'tutor') {
        return 'bg-gray-100 border-l-gray-400';
    }
    
    $colors = [
        'Mathematics' => 'bg-blue-100 border-l-blue-500',
        'CAT' => 'bg-green-100 border-l-green-500',
        'English' => 'bg-yellow-100 border-l-yellow-500',
        'Physical Science' => 'bg-red-100 border-l-red-500'
    ];
    return $colors[$course_name] ?? 'bg-gray-100 border-l-gray-400';
}

// Function to get event type display name (same as teacher-schedule.php)
function getEventTypeDisplay($event_source, $event_type) {
    if ($event_source === 'tutor') {
        return 'TUTOR';
    }
    return 'LECTURE';
}

// Fetch assigned students
$assigned_students = [];
$student_query = "
    SELECT s.id, s.first_name, s.surname, c.course_name
    FROM student_teacher_assignments sta
    JOIN students s ON sta.student_id = s.id
    JOIN courses c ON sta.course_id = c.id
    WHERE sta.teacher_id = $teacher_id
    ORDER BY s.first_name, s.surname
";
$student_result = $conn->query($student_query);
if ($student_result) {
    while ($row = $student_result->fetch_assoc()) {
        $assigned_students[] = $row;
    }
}

// Fetch recent messages (last 5)
$recent_messages = [];
$message_query = "
    SELECT dm.message, dm.created_at, s.first_name, s.surname
    FROM direct_messages dm
    JOIN students s ON dm.sender_id = s.id
    WHERE dm.receiver_id = $teacher_id
    ORDER BY dm.created_at DESC
    LIMIT 5
";
$message_result = $conn->query($message_query);
if ($message_result) {
    while ($row = $message_result->fetch_assoc()) {
        $recent_messages[] = $row;
    }
}

// Get announcements for teachers
$current_time = date('Y-m-d H:i:s');
$announcements_query = "
    SELECT title, message, created_at 
    FROM announcements 
    WHERE is_published = 1 
    AND JSON_CONTAINS(target_audience, '\"teacher\"') 
    AND (scheduled_for IS NULL OR scheduled_for <= ?)
    ORDER BY created_at DESC 
    LIMIT 5
";

$announcements_stmt = $conn->prepare($announcements_query);
$announcements_stmt->bind_param("s", $current_time);
$announcements_stmt->execute();
$announcements_result = $announcements_stmt->get_result();
$teacher_announcements = $announcements_result->fetch_all(MYSQLI_ASSOC);
$announcements_stmt->close();

// Fetch exams requiring marking with deadlines
$pending_marking = [];
$marking_query = "
    SELECT 
        me.id,
        me.title,
        me.marking_deadline,
        c.course_name,
        COUNT(DISTINCT CASE WHEN mea.marking_status = 'pending' THEN mea.id END) as pending_count,
        COUNT(DISTINCT mea.id) as total_attempts
    FROM mock_exams me
    JOIN courses c ON me.course_id = c.id
    LEFT JOIN mock_exam_attempts mea ON me.id = mea.exam_id AND mea.completed_at IS NOT NULL
    WHERE me.marking_type = 'teacher'
    AND me.is_active = 1
    AND me.course_id IN (
        SELECT DISTINCT course_id FROM student_teacher_assignments WHERE teacher_id = $teacher_id
    )
    GROUP BY me.id, me.title, me.marking_deadline, c.course_name
    HAVING pending_count > 0
    ORDER BY me.marking_deadline ASC
    LIMIT 10
";

$marking_result = $conn->query($marking_query);
if ($marking_result) {
    while ($row = $marking_result->fetch_assoc()) {
        $row['urgency'] = getDeadlineUrgency($row['marking_deadline']);
        $pending_marking[] = $row;
    }
}

// Sort by urgency priority (highest priority first)
usort($pending_marking, function($a, $b) {
    $priorityA = $a['urgency'] ? $a['urgency']['priority'] : 0;
    $priorityB = $b['urgency'] ? $b['urgency']['priority'] : 0;
    return $priorityB - $priorityA;
});

// Count total pending submissions
$total_pending = array_sum(array_column($pending_marking, 'pending_count'));

// Fetch recent support cases for teacher - using teacher_id column
$recent_cases = [];
$case_query = "SELECT * FROM support_cases WHERE teacher_id = $teacher_id ORDER BY created_at DESC LIMIT 3";
$case_result = $conn->query($case_query);
if ($case_result) {
    $recent_cases = $case_result->fetch_all(MYSQLI_ASSOC);
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Dashboard - NovaTech FET College</title>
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
        .notification-dot { 
            position: absolute; 
            top: -5px; 
            right: -5px; 
            width: 12px; 
            height: 12px; 
            background-color: #ef4444; 
            border-radius: 50%; 
        }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.5; }
        }
        .animate-pulse-slow {
            animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;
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
                <button class="text-white md:hidden" id="closeSidebar">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="mb-8 p-4 bg-white bg-opacity-10 rounded-lg">
                <div class="flex items-center">
                    <div class="w-12 h-12 bg-gold rounded-full flex items-center justify-center mr-3">
                        <span class="text-navy font-bold"><?php echo $initials; ?></span>
                    </div>
                    <div>
                        <h3 class="font-semibold"><?php echo $teacher_name; ?></h3>
                        <p class="text-gold text-sm">Teacher</p>
                    </div>
                </div>
            </div>
            <nav class="space-y-2">
                <a href="teacher_dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold">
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
                    <i class="fas fa-check-square mr-3"></i>
                    <span>Assignments</span>
                    <?php if ($total_pending > 0): ?>
                    <span class="ml-auto bg-red-500 text-white text-xs px-2 py-1 rounded-full animate-pulse-slow">
                        <?php echo $total_pending; ?>
                    </span>
                    <?php endif; ?>
                </a>
                <a href="tutor-requests.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-chalkboard-teacher mr-3"></i>
                    <span>Tutor Requests</span>
                    <?php if ($pending_tutor_requests_count > 0): ?>
                    <span class="ml-auto bg-red-500 text-white text-xs px-2 py-1 rounded-full animate-pulse-slow">
                        <?php echo $pending_tutor_requests_count; ?>
                    </span>
                    <?php endif; ?>
                </a>
                <a href="teacher-messages.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                </a>
                <a href="teacher-settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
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
                    <button class="text-navy md:hidden" id="menuButton">
                        <i class="fas fa-bars"></i>
                    </button>
                    <h1 class="text-xl font-bold text-navy">Teacher Dashboard</h1>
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
                        <div class="hidden md:block">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                    <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                                </div>
                                <span class="text-navy"><?php echo $teacher_name; ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Dashboard Content -->
        <main class="container mx-auto px-6 py-8 pt-20 md:pt-24">
            <!-- Welcome Banner -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8 dashboard-card">
                <div class="flex flex-col md:flex-row items-center justify-between">
                    <div>
                        <h2 class="text-2xl font-bold text-navy mb-2">Welcome back, <?php echo htmlspecialchars($teacher['first_name']); ?>!</h2>
                        <p class="text-gray-600">
                            <?php if (empty($upcoming_classes)): ?>
                                You have no upcoming lectures or tutor sessions this week.
                            <?php else: ?>
                                You have <strong><?php echo count($upcoming_classes); ?> upcoming session<?php echo count($upcoming_classes) != 1 ? 's' : ''; ?></strong> this week.
                            <?php endif; ?>
                            <?php if ($pending_tutor_requests_count > 0): ?>
                                <strong class="text-red-600">You have <?php echo $pending_tutor_requests_count; ?> pending tutor request<?php echo $pending_tutor_requests_count != 1 ? 's' : ''; ?>.</strong>
                            <?php endif; ?>
                            <?php if (count($recent_messages) > 0): ?>
                                You also have <?php echo count($recent_messages); ?> new message<?php echo count($recent_messages) != 1 ? 's' : ''; ?>.
                            <?php endif; ?>
                        </p>
                    </div>
                    <div class="mt-4 md:mt-0 flex space-x-3">
                        <?php if ($pending_tutor_requests_count > 0): ?>
                        <a href="tutor-requests.php" class="bg-red-500 text-white font-bold py-2 px-6 rounded-lg hover:bg-red-600 transition inline-block">
                            <i class="fas fa-exclamation-circle mr-2"></i>Review Requests
                        </a>
                        <?php endif; ?>
                        <a href="teacher-schedule.php" class="bg-gold text-navy font-bold py-2 px-6 rounded-lg hover:bg-yellow-500 transition inline-block">View Timetable</a>
                    </div>
                </div>
            </div>
			
            <!-- Tutor Requests Alert Banner -->
            <?php if ($pending_tutor_requests_count > 0): ?>
            <div class="bg-gradient-to-r from-red-500 to-orange-500 rounded-xl shadow-lg p-6 mb-8 text-white animate-pulse-slow">
                <div class="flex flex-col md:flex-row items-center justify-between gap-4">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-white bg-opacity-20 rounded-full flex items-center justify-center mr-4">
                            <i class="fas fa-chalkboard-teacher text-2xl"></i>
                        </div>
                        <div>
                            <h3 class="text-lg font-bold mb-1">
                                New Tutor Requests Awaiting Your Response
                            </h3>
                            <p class="text-white text-opacity-90">
                                You have <strong><?php echo $pending_tutor_requests_count; ?> pending tutor request<?php echo $pending_tutor_requests_count != 1 ? 's' : ''; ?></strong> 
                                from students. Please review and respond promptly.
                            </p>
                        </div>
                    </div>
                    <a href="tutor-requests.php" 
                       class="bg-white text-red-600 px-6 py-3 rounded-lg font-bold hover:bg-opacity-90 transition shadow-lg">
                        <i class="fas fa-chalkboard-teacher mr-2"></i>Review Requests
                    </a>
                </div>
            </div>
            <?php endif; ?>

            <!-- Marking Alert Banner -->
            <?php if ($total_pending > 0): ?>
            <div class="bg-gradient-to-r from-orange-500 to-red-500 rounded-xl shadow-lg p-6 mb-8 text-white animate-pulse-slow">
                <div class="flex flex-col md:flex-row items-center justify-between gap-4">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-white bg-opacity-20 rounded-full flex items-center justify-center mr-4">
                            <i class="fas fa-exclamation-triangle text-2xl"></i>
                        </div>
                        <div>
                            <h3 class="text-lg font-bold mb-1">
                                Marking Action Required
                            </h3>
                            <p class="text-white text-opacity-90">
                                You have <strong><?php echo $total_pending; ?> submission<?php echo $total_pending != 1 ? 's' : ''; ?></strong> 
                                waiting to be marked across <?php echo count($pending_marking); ?> exam<?php echo count($pending_marking) != 1 ? 's' : ''; ?>
                            </p>
                        </div>
                    </div>
                    <a href="assignments.php" 
                       class="bg-white text-orange-600 px-6 py-3 rounded-lg font-bold hover:bg-opacity-90 transition shadow-lg">
                        <i class="fas fa-clipboard-check mr-2"></i>Start Marking
                    </a>
                </div>
            </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <!-- Left Column -->
                <div class="lg:col-span-2 space-y-8">
                    <!-- My Students -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy">My Students (<?php echo count($assigned_students); ?>)</h2>
                            <a href="my-students.php" class="text-gold hover:underline">View All</a>
                        </div>
                        <div class="space-y-4" id="studentsList">
                            <?php if (!empty($assigned_students)): ?>
                                <?php foreach (array_slice($assigned_students, 0, 5) as $student): ?>
                                <div class="flex items-center p-3 border border-gray-200 rounded-lg">
                                    <div class="w-10 h-10 bg-blue-100 rounded-full flex items-center justify-center mr-3">
                                        <span class="text-blue-800 font-semibold text-sm">
                                            <?php echo strtoupper(substr($student['first_name'], 0, 1) . substr($student['surname'], 0, 1)); ?>
                                        </span>
                                    </div>
                                    <div>
                                        <div class="font-medium text-gray-900"><?php echo htmlspecialchars($student['first_name'] . ' ' . $student['surname']); ?></div>
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($student['course_name']); ?></div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="text-gray-600 text-center py-4">No students assigned yet.</p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Quick Actions -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h2 class="text-xl font-bold text-navy mb-6">Quick Actions</h2>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <a href="assignments.php" class="p-4 border-2 border-dashed border-gray-300 rounded-lg text-center hover:bg-gray-50 transition relative">
                                <?php if ($total_pending > 0): ?>
                                <span class="absolute top-2 right-2 bg-red-500 text-white text-xs px-2 py-1 rounded-full animate-pulse-slow">
                                    <?php echo $total_pending; ?>
                                </span>
                                <?php endif; ?>
                                <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mx-auto mb-3">
                                    <i class="fas fa-pen text-purple-600 text-xl"></i>
                                </div>
                                <h3 class="font-medium text-navy mb-1">Grade Assignments</h3>
                                <p class="text-sm text-gray-600">Review and provide feedback.</p>
                            </a>
                            <a href="tutor-requests.php" class="p-4 border-2 border-dashed border-gray-300 rounded-lg text-center hover:bg-gray-50 transition relative">
                                <?php if ($pending_tutor_requests_count > 0): ?>
                                <span class="absolute top-2 right-2 bg-red-500 text-white text-xs px-2 py-1 rounded-full animate-pulse-slow">
                                    <?php echo $pending_tutor_requests_count; ?>
                                </span>
                                <?php endif; ?>
                                <div class="w-12 h-12 bg-orange-100 rounded-lg flex items-center justify-center mx-auto mb-3">
                                    <i class="fas fa-chalkboard-teacher text-orange-600 text-xl"></i>
                                </div>
                                <h3 class="font-medium text-navy mb-1">Tutor Requests</h3>
                                <p class="text-sm text-gray-600">Review and schedule sessions.</p>
                            </a>
                            <a href="view-progress.php" class="p-4 border-2 border-dashed border-gray-300 rounded-lg text-center hover:bg-gray-50 transition">
                                <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center mx-auto mb-3">
                                    <i class="fas fa-chart-bar text-yellow-600 text-xl"></i>
                                </div>
                                <h3 class="font-medium text-navy mb-1">View Student Progress</h3>
                                <p class="text-sm text-gray-600">Track performance and analytics.</p>
                            </a>
                            <a href="teacher-messages.php" class="p-4 border-2 border-dashed border-gray-300 rounded-lg text-center hover:bg-gray-50 transition">
                                <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mx-auto mb-3">
                                    <i class="fas fa-envelope text-green-600 text-xl"></i>
                                </div>
                                <h3 class="font-medium text-navy mb-1">Messages</h3>
                                <p class="text-sm text-gray-600">Communicate with students.</p>
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Right Column -->
                <div class="space-y-8">
                    <!-- Tutor Requests Widget -->
                    <?php if ($pending_tutor_requests_count > 0): ?>
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card border-l-4 border-red-500">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy flex items-center">
                                <i class="fas fa-chalkboard-teacher mr-2 text-red-500"></i>
                                Pending Tutor Requests
                            </h2>
                            <span class="px-3 py-1 bg-red-500 text-white rounded-full text-xs font-bold animate-pulse-slow">
                                <?php echo $pending_tutor_requests_count; ?>
                            </span>
                        </div>
                        
                        <div class="text-center py-4">
                            <i class="fas fa-exclamation-circle text-red-500 text-3xl mb-3"></i>
                            <p class="text-gray-700 font-semibold mb-2">
                                You have <?php echo $pending_tutor_requests_count; ?> pending tutor request<?php echo $pending_tutor_requests_count != 1 ? 's' : ''; ?>
                            </p>
                            <p class="text-gray-600 text-sm mb-4">
                                Students are waiting for your response to schedule tutoring sessions.
                            </p>
                            <a href="tutor-requests.php" 
                               class="inline-block bg-red-500 text-white px-4 py-2 rounded-lg hover:bg-red-600 transition font-semibold text-sm">
                                <i class="fas fa-chalkboard-teacher mr-2"></i>Review Now
                            </a>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Marking Deadlines Widget -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy flex items-center">
                                <i class="fas fa-clipboard-check mr-2 text-gold"></i>
                                Marking Deadlines
                            </h2>
                            <?php if ($total_pending > 0): ?>
                            <span class="px-3 py-1 bg-red-500 text-white rounded-full text-xs font-bold animate-pulse-slow">
                                <?php echo $total_pending; ?>
                            </span>
                            <?php endif; ?>
                        </div>
                        
                        <div class="space-y-3" id="markingDeadlinesList">
                            <?php if (!empty($pending_marking)): ?>
                                <?php foreach (array_slice($pending_marking, 0, 5) as $exam): ?>
                                <div class="p-3 border-l-4 rounded-lg <?php echo $exam['urgency']['class']; ?> transition hover:shadow-md">
                                    <div class="flex items-start justify-between mb-2">
                                        <div class="flex-1">
                                            <h3 class="font-semibold text-navy text-sm mb-1">
                                                <?php echo htmlspecialchars($exam['title']); ?>
                                            </h3>
                                            <p class="text-xs text-gray-600 mb-1">
                                                <?php echo htmlspecialchars($exam['course_name']); ?>
                                            </p>
                                        </div>
                                        <span class="px-2 py-1 <?php echo $exam['urgency']['badge_class']; ?> text-white rounded-full text-xs font-semibold ml-2">
                                            <?php echo $exam['pending_count']; ?>
                                        </span>
                                    </div>
                                    
                                    <div class="flex items-center justify-between text-xs mb-2">
                                        <span class="flex items-center">
                                            <i class="fas fa-<?php echo $exam['urgency']['icon']; ?> mr-1"></i>
                                            <?php if ($exam['marking_deadline']): ?>
                                                Due: <?php echo date('M j, g:i A', strtotime($exam['marking_deadline'])); ?>
                                            <?php else: ?>
                                                No deadline set
                                            <?php endif; ?>
                                        </span>
                                        <span class="font-bold">
                                            <?php echo $exam['urgency']['message']; ?>
                                        </span>
                                    </div>
                                    
                                    <div class="mt-2">
                                        <a href="view_mock_exam_results.php?id=<?php echo $exam['id']; ?>" 
                                           class="inline-block text-xs bg-white text-navy px-3 py-1 rounded hover:bg-opacity-90 transition font-semibold">
                                            <i class="fas fa-pen mr-1"></i>Mark Now
                                        </a>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                                
                                <?php if (count($pending_marking) > 5): ?>
                                <div class="text-center pt-2">
                                    <a href="assignments.php" class="text-gold hover:underline text-sm">
                                        View All (<?php echo count($pending_marking); ?> exams)
                                    </a>
                                </div>
                                <?php endif; ?>
                                
                            <?php else: ?>
                                <div class="text-center py-6">
                                    <i class="fas fa-check-circle text-green-500 text-3xl mb-2"></i>
                                    <p class="text-gray-600 text-sm font-semibold">All caught up!</p>
                                    <p class="text-gray-500 text-xs">No pending marking deadlines</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Upcoming Sessions Widget (Same as teacher-schedule.php) -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h2 class="text-xl font-bold text-navy mb-4">Upcoming Sessions This Week</h2>
                        <?php if (empty($upcoming_classes)): ?>
                            <p class="text-gray-600 text-sm">No upcoming sessions this week.</p>
                        <?php else: ?>
                            <div class="space-y-3">
                                <?php foreach (array_slice($upcoming_classes, 0, 5) as $class): ?>
                                    <?php
                                    $color_class = getCourseColor($class['course_name'], $class['event_source']);
                                    $event_type_display = getEventTypeDisplay($class['event_source'], $class['event_type']);
                                    ?>
                                    <div class="border-l-4 pl-4 py-3 <?php echo $color_class; ?>">
                                        <div class="flex justify-between items-start">
                                            <div class="flex-1">
                                                <div class="flex items-center mb-1">
                                                    <span class="font-semibold text-navy mr-2"><?php echo htmlspecialchars($class['course_name']); ?></span>
                                                    <span class="text-xs bg-white px-2 py-1 rounded border <?php echo strpos($color_class, 'gray') ? 'border-gray-300' : 'border-current'; ?>">
                                                        <?php echo $event_type_display; ?>
                                                    </span>
                                                </div>
                                                <p class="text-sm text-gray-600">
                                                    <i class="fas fa-calendar-day mr-1"></i><?php echo $class['day_of_week']; ?> • 
                                                    <i class="fas fa-clock mr-1"></i><?php echo date('h:i A', strtotime($class['start_time'])) . ' - ' . date('h:i A', strtotime($class['end_time'])); ?>
                                                </p>
                                                <?php if ($class['event_source'] == 'tutor' && isset($class['first_name'])): ?>
                                                    <p class="text-xs text-gray-500">
                                                        <i class="fas fa-user mr-1"></i>with <?php echo htmlspecialchars($class['first_name'] . ' ' . $class['surname']); ?>
                                                    </p>
                                                <?php endif; ?>
                                            </div>
                                            <?php if (!empty($class['teams_link'])): ?>
                                                <a href="<?php echo htmlspecialchars($class['teams_link']); ?>" 
                                                   class="bg-gold text-navy px-3 py-2 rounded text-sm font-medium hover:bg-yellow-500 transition flex items-center ml-4" 
                                                   target="_blank">
                                                    <i class="fas fa-video mr-2"></i> Join
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if (count($upcoming_classes) > 5): ?>
                                <div class="text-center pt-4">
                                    <a href="teacher-schedule.php" class="text-gold hover:underline text-sm font-medium">
                                        View All (<?php echo count($upcoming_classes); ?> sessions)
                                    </a>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <!-- Announcements -->
                    <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
                        <div class="flex items-center justify-between mb-4">
                            <h2 class="text-xl font-bold text-navy">📢 Latest Announcements</h2>
                        </div>
                        
                        <div class="space-y-4">
                            <?php if (empty($teacher_announcements)): ?>
                                <div class="text-center py-4 text-gray-500">
                                    <i class="fas fa-bullhorn text-3xl mb-2 text-gray-300"></i>
                                    <p>No announcements at the moment</p>
                                </div>
                            <?php else: ?>
                                <?php foreach ($teacher_announcements as $announcement): ?>
                                    <div class="border-l-4 border-gold pl-4 py-2 hover:bg-gray-50 rounded-r">
                                        <h3 class="font-semibold text-gray-900"><?= htmlspecialchars($announcement['title']) ?></h3>
                                        <p class="text-sm text-gray-600 mt-1"><?= htmlspecialchars($announcement['message']) ?></p>
                                        <p class="text-xs text-gray-500 mt-2">
                                            <?= date('M j, Y g:i A', strtotime($announcement['created_at'])) ?>
                                        </p>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
				</div>
            </div>

            <!-- Support Cases Section - Added at the bottom -->
            <div class="mt-8">
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex justify-between items-center mb-4">
                        <h2 class="text-xl font-bold text-navy">📋 Support Center</h2>
                    </div>
                    <div class="mb-6">
                        <p class="text-gray-600 mb-4">Need assistance? Log a support case and our team will help you promptly.</p>
                        <a href="teacher_log_case.php" class="bg-gold text-navy font-bold py-2 px-6 rounded-lg hover:bg-yellow-500 transition inline-block">
                            Log Support Case
                        </a>
                    </div>

                    <!-- Recent Cases Section -->
                    <div class="border-t pt-6">
                        <h3 class="text-lg font-bold text-navy mb-4">Your Recent Cases</h3>
                        <?php if (empty($recent_cases)): ?>
                            <p class="text-sm text-gray-600 italic">No recent support cases. Need help? Log your first case above.</p>
                        <?php else: ?>
                            <div class="space-y-4">
                                <?php foreach ($recent_cases as $case): ?>
                                    <a href="teacher_view_case.php?id=<?= $case['id'] ?>" class="block hover:no-underline">
                                        <div class="flex justify-between items-center p-4 bg-gray-50 rounded-lg hover:bg-gray-100 transition cursor-pointer group">
                                            <div class="flex-1">
                                                <div class="font-semibold text-navy group-hover:text-gold transition"><?= $case['case_number'] ?></div>
                                                <div class="text-sm text-gray-600 truncate"><?= htmlspecialchars($case['subject']) ?></div>
                                                <div class="text-xs text-gray-500 mt-1">
                                                    Created: <?= date('M j, Y', strtotime($case['created_at'])) ?>
                                                </div>
                                            </div>
                                            <div class="flex items-center space-x-3">
                                                <span class="text-xs font-medium px-3 py-1 rounded-full 
                                                    <?= $case['status'] === 'Open' ? 'bg-yellow-100 text-yellow-800' : 
                                                       ($case['status'] === 'Resolved' ? 'bg-green-100 text-green-800' : 
                                                       ($case['status'] === 'In Progress' ? 'bg-blue-100 text-blue-800' : 'bg-gray-100 text-gray-800')) ?>">
                                                    <?= $case['status'] ?>
                                                </span>
                                                <span class="text-gold opacity-0 group-hover:opacity-100 transition-opacity">
                                                    <i class="fas fa-external-link-alt text-sm"></i>
                                                </span>
                                            </div>
                                        </div>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                            <div class="mt-4 text-center">
                                <a href="teacher_log_case.php" class="text-gold hover:underline font-medium">View All Cases →</a>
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
        
        if (menuButton && sidebar && overlay) {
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
        const notificationList = document.getElementById('notificationList');
        const notificationDot = document.getElementById('notificationDot');

        notificationButton.addEventListener('click', () => {
            notificationDropdown.classList.toggle('hidden');
            if (!notificationDropdown.classList.contains('hidden')) {
                markNotificationsAsRead();
            }
        });

        function fetchNotifications() {
            fetch('teacher-notifications_api.php?action=get_notifications')
                .then(response => response.json())
                .then(data => {
                    if (data.error) {
                        console.error('Error fetching notifications:', data.error);
                        return;
                    }
                    notificationList.innerHTML = '';
                    let unreadCount = 0;

                    if (data.notifications && data.notifications.length === 0) {
                        notificationList.innerHTML = '<p class="p-4 text-sm text-gray-600">No notifications</p>';
                    } else if (data.notifications) {
                        data.notifications.forEach(notification => {
                            if (!notification.is_read) unreadCount++;
                            const notificationItem = document.createElement('div');
                            notificationItem.className = 'p-4 hover:bg-gray-50 cursor-pointer';
                            notificationItem.innerHTML = `
                                <div class="flex items-start">
                                    <i class="fas fa-${getNotificationIcon(notification.type)} text-${getNotificationColor(notification.type)} mr-3 mt-1"></i>
                                    <div>
                                        <p class="text-sm text-gray-800">${notification.message}</p>
                                        <p class="text-xs text-gray-500">${notification.time_ago}</p>
                                    </div>
                                </div>
                            `;
                            notificationList.appendChild(notificationItem);
                        });
                    }

                    notificationDot.classList.toggle('hidden', unreadCount === 0);
                    
                    // Also fetch tutor requests count
                    fetchTutorRequestsCount();
                })
                .catch(error => {
                    console.error('Error fetching notifications:', error);
                });
        }

        function fetchTutorRequestsCount() {
            fetch('teacher-notifications_api.php?action=get_tutor_requests_count')
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.pending_count > 0) {
                        // Update the tutor requests badge in the sidebar
                        const tutorRequestsLink = document.querySelector('a[href="tutor-requests.php"]');
                        if (tutorRequestsLink) {
                            let badge = tutorRequestsLink.querySelector('.bg-red-500');
                            if (!badge) {
                                badge = document.createElement('span');
                                badge.className = 'ml-auto bg-red-500 text-white text-xs px-2 py-1 rounded-full animate-pulse-slow';
                                tutorRequestsLink.appendChild(badge);
                            }
                            badge.textContent = data.pending_count;
                        }
                    }
                })
                .catch(error => {
                    console.error('Error fetching tutor requests count:', error);
                });
        }

        function getNotificationIcon(type) {
            const icons = {
                general: 'bell',
                assignment: 'file-alt',
                live_lesson: 'video',
                exam: 'clipboard-check',
                message: 'envelope',
                student: 'user-graduate',
                tutor_request: 'chalkboard-teacher'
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
                student: 'indigo-600',
                tutor_request: 'red-600'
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