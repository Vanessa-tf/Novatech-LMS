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

// Check for unread messages - FIXED: Only count messages from existing users
$unread_messages_count = 0;
$message_count_result = $conn->query("
    SELECT COUNT(*) as unread_count 
    FROM direct_messages dm
    WHERE dm.receiver_id = $teacher_id 
    AND dm.is_read = 0
    AND EXISTS (
        SELECT 1 FROM students WHERE id = dm.sender_id
        UNION ALL
        SELECT 1 FROM financiers WHERE id = dm.sender_id  
        UNION ALL
        SELECT 1 FROM users WHERE id = dm.sender_id
    )
");
if ($message_count_result && $message_count_result->num_rows > 0) {
    $message_data = $message_count_result->fetch_assoc();
    $unread_messages_count = $message_data['unread_count'];
}

// Check for unread support case updates - FIXED: Only count cases with actual new updates
$unread_case_updates_count = 0;
$case_updates_result = $conn->query("
    SELECT COUNT(*) as unread_count 
    FROM support_cases 
    WHERE teacher_id = $teacher_id 
    AND status != 'Open'
    AND (
        -- Case has been updated since teacher last viewed it
        (last_viewed_by_teacher IS NULL AND updated_at > created_at)
        OR 
        (last_viewed_by_teacher IS NOT NULL AND updated_at > last_viewed_by_teacher)
        OR
        -- Case has admin responses that teacher hasn't seen
        EXISTS (
            SELECT 1 FROM case_responses cr 
            WHERE cr.case_id = support_cases.id 
            AND cr.user_type = 'Admin'
            AND (last_viewed_by_teacher IS NULL OR cr.created_at > last_viewed_by_teacher)
        )
    )
");
if ($case_updates_result && $case_updates_result->num_rows > 0) {
    $case_data = $case_updates_result->fetch_assoc();
    $unread_case_updates_count = $case_data['unread_count'];
}

// Calculate total notifications for dashboard badge
$total_notifications = $unread_messages_count + $unread_case_updates_count;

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

// Combine schedules - same as teacher-schedule.php
$full_schedule = $teacher_schedule;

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
        /* Custom scrollbar for announcements */
        .announcements-container {
            max-height: 400px;
            overflow-y: auto;
        }
        .announcements-container::-webkit-scrollbar {
            width: 6px;
        }
        .announcements-container::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 10px;
        }
        .announcements-container::-webkit-scrollbar-thumb {
            background: #c1c1c1;
            border-radius: 10px;
        }
        .announcements-container::-webkit-scrollbar-thumb:hover {
            background: #a8a8a8;
        }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            60% { opacity: 0.6; }
        }
        .animate-pulse-slow {
            animation: pulse 6s cubic-bezier(0.4, 0, 0.6, 1) infinite;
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
                <a href="teacher_dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold relative">
                    <i class="fas fa-tachometer-alt mr-3"></i><span>Dashboard</span>
                    <?php if ($total_notifications > 0): ?>
                    <span id="dashboardBadge" class="ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                        <?php echo $total_notifications; ?>
                    </span>
                    <?php endif; ?>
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
                    <span class="ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                        <?php echo $total_pending; ?>
                    </span>
                    <?php endif; ?>
                </a>
                <a href="teacher-messages.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white relative">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                    <?php if ($unread_messages_count > 0): ?>
                    <span id="messagesBadge" class="ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                        <?php echo $unread_messages_count; ?>
                    </span>
                    <?php endif; ?>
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
                        <div class="hidden md:flex items-center">
                            <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                            </div>
                            <span class="text-navy"><?php echo $teacher_name; ?></span>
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
                                You have no upcoming lectures this week.
                            <?php else: ?>
                                You have <strong><?php echo count($upcoming_classes); ?> upcoming session<?php echo count($upcoming_classes) != 1 ? 's' : ''; ?></strong> this week.
                            <?php endif; ?>
                            <?php if ($total_notifications > 0): ?>
                                <strong class="text-red-500">You have <?php echo $total_notifications; ?> new notification<?php echo $total_notifications != 1 ? 's' : ''; ?>.</strong>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
            </div>
			
            <!-- Dynamic Alert Banners - All gold -->
            <div id="markingAlert" class="hidden bg-gradient-to-r from-yellow-500 to-yellow-600 rounded-xl shadow-lg p-6 mb-8 text-white animate-pulse-slow">
                <div class="flex flex-col md:flex-row items-center justify-between gap-4">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-white bg-opacity-20 rounded-full flex items-center justify-center mr-4">
                            <i class="fas fa-clipboard-check text-2xl"></i>
                        </div>
                        <div>
                            <h3 class="text-lg font-bold mb-1">
                                Marking Action Required
                            </h3>
                            <p class="text-white text-opacity-90" id="markingMessage"></p>
                        </div>
                    </div>
                    <a href="assignments.php" 
                       class="bg-white text-yellow-600 px-6 py-3 rounded-lg font-bold hover:bg-opacity-90 transition shadow-lg">
                        <i class="fas fa-clipboard-check mr-2"></i>Start Marking
                    </a>
                </div>
            </div>

            <div id="messagesAlert" class="hidden bg-gradient-to-r from-yellow-500 to-yellow-600 rounded-xl shadow-lg p-6 mb-8 text-white animate-pulse-slow">
                <div class="flex flex-col md:flex-row items-center justify-between gap-4">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-white bg-opacity-20 rounded-full flex items-center justify-center mr-4">
                            <i class="fas fa-envelope text-2xl"></i>
                        </div>
                        <div>
                            <h3 class="text-lg font-bold mb-1">
                                New Messages
                            </h3>
                            <p class="text-white text-opacity-90" id="messagesMessage"></p>
                        </div>
                    </div>
                    <a href="teacher-messages.php" 
                       class="bg-white text-yellow-600 px-6 py-3 rounded-lg font-bold hover:bg-opacity-90 transition shadow-lg">
                        <i class="fas fa-envelope mr-2"></i>View Messages
                    </a>
                </div>
            </div>

            <div id="supportCasesAlert" class="hidden bg-gradient-to-r from-yellow-500 to-yellow-600 rounded-xl shadow-lg p-6 mb-8 text-white animate-pulse-slow">
                <div class="flex flex-col md:flex-row items-center justify-between gap-4">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-white bg-opacity-20 rounded-full flex items-center justify-center mr-4">
                            <i class="fas fa-headset text-2xl"></i>
                        </div>
                        <div>
                            <h3 class="text-lg font-bold mb-1">
                                Support Case Updates
                            </h3>
                            <p class="text-white text-opacity-90" id="supportCasesMessage"></p>
                        </div>
                    </div>
                    <a href="teacher_view_case.php" 
                       class="bg-white text-yellow-600 px-6 py-3 rounded-lg font-bold hover:bg-opacity-90 transition shadow-lg">
                        <i class="fas fa-headset mr-2"></i>View Cases
                    </a>
                </div>
            </div>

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
                                <span class="absolute top-2 right-2 bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                                    <?php echo $total_pending; ?>
                                </span>
                                <?php endif; ?>
                                <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mx-auto mb-3">
                                    <i class="fas fa-pen text-purple-600 text-xl"></i>
                                </div>
                                <h3 class="font-medium text-navy mb-1">Grade Assignments</h3>
                                <p class="text-sm text-gray-600">Review and provide feedback.</p>
                            </a>
                            <a href="view-progress.php" class="p-4 border-2 border-dashed border-gray-300 rounded-lg text-center hover:bg-gray-50 transition">
                                <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center mx-auto mb-3">
                                    <i class="fas fa-chart-bar text-yellow-600 text-xl"></i>
                                </div>
                                <h3 class="font-medium text-navy mb-1">View Student Progress</h3>
                                <p class="text-sm text-gray-600">Track performance and analytics.</p>
                            </a>
                            <a href="teacher-messages.php" class="p-4 border-2 border-dashed border-gray-300 rounded-lg text-center hover:bg-gray-50 transition relative">
                                <?php if ($unread_messages_count > 0): ?>
                                <span class="absolute top-2 right-2 bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                                    <?php echo $unread_messages_count; ?>
                                </span>
                                <?php endif; ?>
                                <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mx-auto mb-3">
                                    <i class="fas fa-envelope text-green-600 text-xl"></i>
                                </div>
                                <h3 class="font-medium text-navy mb-1">Messages</h3>
                                <p class="text-sm text-gray-600">Communicate with students.</p>
                            </a>
                            <a href="teacher-live-lessons.php" class="p-4 border-2 border-dashed border-gray-300 rounded-lg text-center hover:bg-gray-50 transition">
                                <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mx-auto mb-3">
                                    <i class="fas fa-video text-red-600 text-xl"></i>
                                </div>
                                <h3 class="font-medium text-navy mb-1">Live Lessons</h3>
                                <p class="text-sm text-gray-600">Conduct online classes.</p>
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Right Column -->
                <div class="space-y-8">
                    <!-- Marking Deadlines Widget -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy flex items-center">
                                <i class="fas fa-clipboard-check mr-2 text-gold"></i>
                                Marking Deadlines
                            </h2>
                            <?php if ($total_pending > 0): ?>
                            <span class="px-3 py-1 bg-gold text-navy rounded-full text-xs font-bold animate-pulse-slow">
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

                    <!-- Upcoming Sessions Widget -->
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
                        
                        <div class="space-y-4 announcements-container <?php echo count($teacher_announcements) > 2 ? 'max-h-80' : ''; ?>">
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
                        <?php if ($unread_case_updates_count > 0): ?>
                        <span id="supportCasesBadge" class="bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                            <?php echo $unread_case_updates_count; ?> new update<?php echo $unread_case_updates_count != 1 ? 's' : ''; ?>
                        </span>
                        <?php endif; ?>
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
                                    <?php
                                    // Check if case has updates by comparing updated_at with last_viewed_by_teacher
                                    $has_update = (
                                        ($case['last_viewed_by_teacher'] === null && $case['updated_at'] > $case['created_at']) ||
                                        ($case['last_viewed_by_teacher'] !== null && $case['updated_at'] > $case['last_viewed_by_teacher'])
                                    );
                                    ?>
                                    <a href="teacher_view_case.php?id=<?= $case['id'] ?>" class="block hover:no-underline">
                                        <div class="flex justify-between items-center p-4 bg-gray-50 rounded-lg hover:bg-gray-100 transition cursor-pointer group relative">
                                            <?php if ($has_update): ?>
                                            <span class="absolute -top-1 -right-1 w-3 h-3 bg-red-500 rounded-full animate-pulse"></span>
                                            <?php endif; ?>
                                            <div class="flex-1">
                                                <div class="font-semibold text-navy group-hover:text-gold transition"><?= $case['case_number'] ?></div>
                                                <div class="text-sm text-gray-600 truncate"><?= htmlspecialchars($case['subject']) ?></div>
                                                <div class="text-xs text-gray-500 mt-1">
                                                    Created: <?= date('M j, Y', strtotime($case['created_at'])) ?>
                                                    <?php if ($case['updated_at'] > $case['created_at']): ?>
                                                        | Updated: <?= date('M j, Y', strtotime($case['updated_at'])) ?>
                                                    <?php endif; ?>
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
                                <a href="teacher_view_case.php" class="text-gold hover:underline font-medium">View All Cases →</a>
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

        // Function to update notification badges and alerts
        function updateNotifications(data) {
            if (data.error) {
                console.error('Error fetching notifications:', data.error);
                return;
            }

            const counts = data.counts || {};
            const messagesCount = counts.messages || 0;
            const supportCasesCount = counts.support_cases || 0;
            const markingCount = counts.marking || 0;
            const totalNotifications = messagesCount + supportCasesCount;

            // Update dashboard badge
            const dashboardBadge = document.getElementById('dashboardBadge');
            if (totalNotifications > 0) {
                if (!dashboardBadge) {
                    const dashboardLink = document.querySelector('a[href="teacher_dashboard.php"]');
                    const badge = document.createElement('span');
                    badge.id = 'dashboardBadge';
                    badge.className = 'ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow';
                    dashboardLink.appendChild(badge);
                }
                document.getElementById('dashboardBadge').textContent = totalNotifications;
            } else if (dashboardBadge) {
                dashboardBadge.remove();
            }
            
            // Update messages badge
            const messagesBadge = document.getElementById('messagesBadge');
            if (messagesCount > 0) {
                if (!messagesBadge) {
                    const messagesLink = document.querySelector('a[href="teacher-messages.php"]');
                    const badge = document.createElement('span');
                    badge.id = 'messagesBadge';
                    badge.className = 'ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow';
                    messagesLink.appendChild(badge);
                }
                document.getElementById('messagesBadge').textContent = messagesCount;
            } else if (messagesBadge) {
                messagesBadge.remove();
            }

            // Update support cases badge
            const supportCasesBadge = document.getElementById('supportCasesBadge');
            if (supportCasesCount > 0) {
                if (!supportCasesBadge) {
                    const supportCasesElement = document.querySelector('.bg-white.rounded-xl.shadow-lg.p-6.dashboard-card .flex.justify-between.items-center.mb-4');
                    const badge = document.createElement('span');
                    badge.id = 'supportCasesBadge';
                    badge.className = 'bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow';
                    supportCasesElement.appendChild(badge);
                }
                document.getElementById('supportCasesBadge').textContent = supportCasesCount + ' new update' + (supportCasesCount !== 1 ? 's' : '');
            } else if (supportCasesBadge) {
                supportCasesBadge.remove();
            }

            // Update alert banners
            updateAlertBanner('markingAlert', 'markingMessage', markingCount, 
                'You have ' + markingCount + ' submission' + (markingCount !== 1 ? 's' : '') + ' waiting to be marked.');

            updateAlertBanner('messagesAlert', 'messagesMessage', messagesCount, 
                'You have ' + messagesCount + ' unread message' + (messagesCount !== 1 ? 's' : '') + ' waiting for your attention.');

            updateAlertBanner('supportCasesAlert', 'supportCasesMessage', supportCasesCount, 
                'You have ' + supportCasesCount + ' support case update' + (supportCasesCount !== 1 ? 's' : '') + ' that require your attention.');
        }

        // Function to show/hide alert banners based on count
        function updateAlertBanner(bannerId, messageId, count, message) {
            const banner = document.getElementById(bannerId);
            const messageElement = document.getElementById(messageId);
            
            if (count > 0) {
                if (messageElement) {
                    messageElement.textContent = message;
                }
                if (banner) {
                    banner.classList.remove('hidden');
                }
            } else {
                if (banner) {
                    banner.classList.add('hidden');
                }
            }
        }

        // Auto-refresh notifications every 30 seconds
        function refreshNotifications() {
            fetch('teacher_get_notifications.php')
                .then(response => response.json())
                .then(data => {
                    updateNotifications(data);
                })
                .catch(error => {
                    console.error('Error refreshing notifications:', error);
                });
        }

        // Initial fetch and periodic updates
        fetch('teacher_get_notifications.php')
            .then(response => response.json())
            .then(data => {
                updateNotifications(data);
            })
            .catch(error => {
                console.error('Error fetching notifications:', error);
            });

        setInterval(refreshNotifications, 30000);
    </script>
</body>
</html>