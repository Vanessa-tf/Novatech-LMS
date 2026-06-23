
<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");
// AUTO-DELETE EXPIRED ANNOUNCEMENTS - ADD THIS AT THE TOP
try {
    $cleanup_stmt = $pdo->prepare("DELETE FROM announcements WHERE expires_at IS NOT NULL AND expires_at < NOW()");
    $cleanup_stmt->execute();
} catch (Exception $e) {
    // Silent fail - don't interrupt the page if cleanup fails
}
// END OF AUTO-DELETE CODE
// Set timezone to match schedule.php
date_default_timezone_set('Africa/Johannesburg');
// Check if user is logged in and has 'student' role
check_session();
if ($_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}
// Fetch user details
$user_id = $_SESSION['user_id'];
try {
    $stmt = $pdo->prepare("SELECT first_name, package_selected FROM students WHERE id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        error_log("User $user_id not found in students table");
        session_destroy();
        header("Location: login.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching student $user_id: " . $e->getMessage());
    session_destroy();
        header("Location: login.php");
    exit;
}
// Get user's initials for avatar
$username = htmlspecialchars($user['first_name']);
$initials = strtoupper(substr($username, 0, 2));
// Define package features and subject limits
$package_features = [
    'Basic' => ['subjects' => 1, 'features' => ['courses', 'past_papers']],
    'Standard' => ['subjects' => 2, 'features' => ['courses', 'past_papers', 'live_lessons', 'progress_tracking']],
    'Premium' => ['subjects' => 4, 'features' => ['courses', 'past_papers', 'live_lessons', 'progress_tracking', 'mock_exams', 'social_forums', 'tutor_support']]
];
$package = $user['package_selected'] ?? 'Basic';
$max_subjects = $package_features[$package]['subjects'] ?? 1;
$features = $package_features[$package]['features'] ?? ['courses', 'past_papers'];
// Fetch enrolled courses (limited by package)
$courses = [];
try {
    $stmt = $pdo->prepare("
        SELECT e.course_id, e.course_name, e.progress, e.target_progress, e.lessons_remaining 
        FROM enrollments e 
        WHERE e.user_id = :user_id 
        LIMIT :max_subjects
    ");
    $stmt->bindValue('user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindValue('max_subjects', $max_subjects, PDO::PARAM_INT);
    $stmt->execute();
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching enrollments for user $user_id: " . $e->getMessage());
    $courses = [];
}
// Fetch schedule (lectures and tutor sessions) similar to schedule.php
$schedule = [];
if (in_array('live_lessons', $features) && !empty($courses)) {
    $course_ids = array_column($courses, 'course_id');
    $placeholders = implode(',', array_fill(0, count($course_ids), '?'));
    try {
        $stmt = $pdo->prepare("
            SELECT s.course_id, s.course_name, s.day_of_week, s.start_time, s.end_time, 
                   s.event_type, s.teams_link, 'fixed' AS event_source, NULL as is_tutor_session,
                   u.first_name as teacher_first_name, u.last_name as teacher_last_name
            FROM schedules s
            LEFT JOIN student_teacher_assignments sta ON s.course_id = sta.course_id
            LEFT JOIN users u ON sta.teacher_id = u.id
            WHERE s.course_id IN ($placeholders) AND s.event_type = 'lecture'
            GROUP BY s.id
            UNION
            SELECT t.course_id, c.course_name, t.scheduled_day as day_of_week, 
                   t.scheduled_start_time as start_time, t.scheduled_end_time as end_time, 
                   'tutor' as event_type, t.teams_link, 'tutor' AS event_source, 
                   1 as is_tutor_session,
                   u.first_name as teacher_first_name, u.last_name as teacher_last_name
            FROM tutor_requests t
            JOIN courses c ON t.course_id = c.id
            LEFT JOIN users u ON t.assigned_tutor_id = u.id
            WHERE t.student_id = ? AND t.status = 'approved' AND t.course_id IN ($placeholders)
            ORDER BY FIELD(day_of_week, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), start_time
        ");
        $stmt->execute(array_merge($course_ids, [$user_id], $course_ids));
        $schedule = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching schedule for user $user_id: " . $e->getMessage());
    }
}
// Compute upcoming lessons (from today onwards)
$upcoming_lessons = [];
$days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
if (!empty($schedule)) {
    $today = date('l');
    $upcoming_lessons = array_filter($schedule, function($event) use ($today, $days) {
        $event_day_index = array_search($event['day_of_week'], $days);
        $today_index = array_search($today, $days);
        return $event_day_index >= $today_index;
    });
}
// Prepare display lessons (limit to 2)
$display_lessons = array_slice($upcoming_lessons, 0, 2);
// Add display properties to each lesson
foreach ($display_lessons as &$lesson) {
    $current_date = new DateTime();
    $current_day = date('l');
    $event_day = $lesson['day_of_week'];
    $days_ahead = (array_search($event_day, $days) - array_search($current_day, $days) + 7) % 7;
    $lesson_datetime = clone $current_date;
    $lesson_datetime->modify("+$days_ahead days");
    $lesson_date = $lesson_datetime->format('Y-m-d');
    $lesson_day_display = $lesson_datetime->format('M d');
    if ($lesson_date === date('Y-m-d')) {
        $lesson_day_display = 'Today';
        $lesson['color'] = 'bg-gold';
        $lesson['text_color'] = 'text-navy';
    } elseif ($lesson_date === date('Y-m-d', strtotime('+1 day'))) {
        $lesson_day_display = 'Tomorrow';
        $lesson['color'] = 'bg-blue-100';
        $lesson['text_color'] = 'text-blue-800';
    } else {
        $lesson['color'] = 'bg-gray-100';
        $lesson['text_color'] = 'text-gray-800';
    }
    $lesson['day'] = $lesson_day_display;
    $lesson['time'] = date('h:i A', strtotime($lesson['start_time'])) . ' - ' . date('h:i A', strtotime($lesson['end_time']));
    $lesson['link'] = $lesson['teams_link'] ?? '';
}
// Fetch past exam papers for enrolled courses
$past_papers = [];
if (in_array('past_papers', $features) && !empty($courses)) {
    $course_ids = implode(',', array_column($courses, 'course_id'));
    try {
        $stmt = $pdo->prepare("
            SELECT ep.title, ep.description, ep.file_link, ep.year, c.course_name 
            FROM exam_papers ep 
            JOIN courses c ON ep.course_id = c.id 
            WHERE ep.course_id IN ($course_ids) 
            ORDER BY ep.year DESC 
            LIMIT 2
        ");
        $stmt->execute();
        $past_papers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching past papers for user $user_id: " . $e->getMessage());
    }
}
// Calculate assignments due
$assignments_due = array_sum(array_column($courses, 'lessons_remaining'));
// Fetch recent support cases - ONLY cases logged by the student themselves
$recent_cases = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM support_cases WHERE student_id = :student_id AND logged_by_role = 'student' ORDER BY created_at DESC LIMIT 3");
    $stmt->execute([':student_id' => $user_id]);
    $recent_cases = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching support cases for user $user_id: " . $e->getMessage());
}
// Get announcements for students (published and targeted to students)
$current_time = date('Y-m-d H:i:s');
$announcements_stmt = $pdo->prepare("
    SELECT title, message, created_at 
    FROM announcements 
    WHERE is_published = 1 
    AND JSON_CONTAINS(target_audience, '\"student\"') 
    AND (scheduled_for IS NULL OR scheduled_for <= :current_time)
    ORDER BY created_at DESC 
    LIMIT 5
");
$announcements_stmt->execute([':current_time' => $current_time]);
$student_announcements = $announcements_stmt->fetchAll(PDO::FETCH_ASSOC);
// Define chapters for each subject
$subject_chapters = [
    'Mathematics' => [
        'Chapter 1: Algebra and Equations',
        'Chapter 2: Functions and Graphs',
        'Chapter 3: Trigonometry',
        'Chapter 4: Calculus',
        'Chapter 5: Statistics and Probability',
        'Chapter 6: Euclidean Geometry',
        'Chapter 7: Analytical Geometry',
        'Chapter 8: Financial Mathematics'
    ],
    'Physical Sciences' => [
        'Chapter 1: Mechanics',
        'Chapter 2: Waves, Sound and Light',
        'Chapter 3: Electricity and Magnetism',
        'Chapter 4: Matter and Materials',
        'Chapter 5: Chemical Change',
        'Chapter 6: Chemical Systems',
        'Chapter 7: Reactions and Rates',
        'Chapter 8: Organic Chemistry'
    ],
    'CAT' => [
        'Chapter 1: Introduction to Computers',
        'Chapter 2: Hardware and Software',
        'Chapter 3: Networks and Security',
        'Chapter 4: Spreadsheets and Databases',
        'Chapter 5: Programming Basics',
        'Chapter 6: Web Development',
        'Chapter 7: Systems Analysis',
        'Chapter 8: IT Project Management'
    ],
    'English' => [
        'Chapter 1: Grammar Fundamentals',
        'Chapter 2: Essay Writing',
        'Chapter 3: Poetry Analysis',
        'Chapter 4: Prose Analysis',
        'Chapter 5: Comprehension Skills',
        'Chapter 6: Creative Writing',
        'Chapter 7: Oral Communication',
        'Chapter 8: Literary Devices'
    ]
];
// Function to get event type display name
function getEventTypeDisplay($event_source, $event_type) {
    if ($event_source === 'tutor') {
        return 'TUTOR';
    }
    return 'LECTURE';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Dashboard - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
        .progress-bar { transition: width 1s ease-in-out; }
        .notification-dot { position: absolute; top: -5px; right: -5px; width: 12px; height: 12px; background-color: #ef4444; border-radius: 50%; }
        .chapter-list { max-height: 0; overflow: hidden; transition: max-height 0.3s ease-out; }
        .chapter-list.active { max-height: 500px; }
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
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars"></i></button>
                    <h1 class="text-xl font-bold text-navy">Student Dashboard</h1>
                    <div class="flex items-center space-x-4">
                        <div class="relative">
                            <button id="notificationButton" class="text-navy relative">
                                <i class="fas fa-bell"></i>
                                <span id="notificationDot" class="notification-dot hidden"></span>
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
                                    <a href="notifications.php" class="text-gold hover:underline text-sm">View All Notifications</a>
                                </div>
                            </div>
                        </div>
                        <div class="hidden md:block">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                    <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                                </div>
                                <span class="text-navy"><?php echo $username; ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>
        <!-- Dashboard Content -->
        <main class="container mx-auto px-6 py-8">
            <!-- Welcome Banner -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8 dashboard-card">
                <div class="flex flex-col md:flex-row items-center justify-between">
                    <div>
                        <h2 class="text-2xl font-bold text-navy mb-2">Welcome back, <?php echo $username; ?>!</h2>
                        <p class="text-gray-600">
                            You have 
                            <a href="schedule.php" class="text-gold hover:underline font-medium">
                                <?php echo count($upcoming_lessons); ?> upcoming live lessons.
                            </a> 
                        </p>
                    </div>
                </div>
            </div>
            <!-- Announcements Section - Placed under Welcome Banner -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8 dashboard-card">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-xl font-bold text-navy">📢 Latest Announcements</h2>
                    <span class="bg-navy text-white px-3 py-1 rounded-full text-sm">
                        <?= count($student_announcements) ?> New
                    </span>
                </div>
                <div class="space-y-4">
                    <?php if (empty($student_announcements)): ?>
                        <div class="text-center py-4 text-gray-500">
                            <i class="fas fa-bullhorn text-3xl mb-2 text-gray-300"></i>
                            <p>No announcements at the moment</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($student_announcements as $announcement): ?>
                            <div class="border-l-4 border-gold pl-4 py-2 hover:bg-gray-50 rounded-r transition">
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
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <!-- Left Column -->
                <div class="lg:col-span-2 space-y-8">
                    <?php if (in_array('progress_tracking', $features) && !empty($courses)): ?>
                    <!-- Progress Overview -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h2 class="text-xl font-bold text-navy mb-6">Progress Overview</h2>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <?php foreach ($courses as $course): ?>
                            <div>
                                <h3 class="font-semibold text-navy mb-3"><?php echo htmlspecialchars($course['course_name']); ?></h3>
                                <div class="w-full bg-gray-200 rounded-full h-2.5">
                                    <div class="bg-gold h-2.5 rounded-full progress-bar" style="width: <?php echo $course['progress']; ?>%"></div>
                                </div>
                                <div class="flex justify-between text-sm text-gray-600 mt-2">
                                    <span><?php echo $course['progress']; ?>% Complete</span>
                                    <span><?php echo $course['progress'] / 5; ?>/20 Topics</span>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php if (in_array('courses', $features)): ?>
                    <!-- My Subjects Card - Updated to match my-courses.php -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy">My Subjects</h2>
                            <a href="my-courses.php" class="text-gold hover:underline">View All</a>
                        </div>
                        <?php if (empty($courses)): ?>
                            <p class="text-gray-600">You are not enrolled in any courses yet. <a href="enroll.php" class="text-gold hover:underline">Enroll now</a>.</p>
                        <?php else: ?>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <?php foreach ($courses as $index => $course): ?>
                                    <div class="border border-gray-200 rounded-lg p-4 hover:shadow-md transition">
                                        <div class="flex items-center mb-3">
                                            <div class="w-10 h-10 <?php 
                                                if (strpos(strtolower($course['course_name']), 'physics') !== false || strpos(strtolower($course['course_name']), 'physical science') !== false) {
                                                    echo 'bg-red-100';
                                                } elseif (strpos(strtolower($course['course_name']), 'math') !== false) {
                                                    echo 'bg-blue-100';
                                                } elseif (strpos(strtolower($course['course_name']), 'cat') !== false || strpos(strtolower($course['course_name']), 'computer') !== false) {
                                                    echo 'bg-green-100';
                                                } elseif (strpos(strtolower($course['course_name']), 'english') !== false) {
                                                    echo 'bg-yellow-100';
                                                } else {
                                                    echo $index % 4 == 0 ? 'bg-red-100' : ($index % 4 == 1 ? 'bg-blue-100' : ($index % 4 == 2 ? 'bg-green-100' : 'bg-yellow-100'));
                                                }
                                            ?> rounded-lg flex items-center justify-center mr-3">
                                                <i class="fas <?php 
                                                    if (strpos(strtolower($course['course_name']), 'physics') !== false || strpos(strtolower($course['course_name']), 'physical science') !== false) {
                                                        echo 'fa-atom text-red-600';
                                                    } elseif (strpos(strtolower($course['course_name']), 'math') !== false) {
                                                        echo 'fa-calculator text-blue-600';
                                                    } elseif (strpos(strtolower($course['course_name']), 'cat') !== false || strpos(strtolower($course['course_name']), 'computer') !== false) {
                                                        echo 'fa-computer text-green-600';
                                                    } elseif (strpos(strtolower($course['course_name']), 'english') !== false) {
                                                        echo 'fa-book text-yellow-600';
                                                    } else {
                                                        echo $index % 4 == 0 ? 'fa-atom text-green-600' : ($index % 4 == 1 ? 'fa-calculator text-yellow-600' : ($index % 4 == 2 ? 'fa-computer text-purple-600' : 'fa-book-open text-blue-600'));
                                                    }
                                                ?>"></i>
                                            </div>
                                            <h3 class="font-semibold text-navy"><?php echo htmlspecialchars($course['course_name']); ?></h3>
                                        </div>
                                        <p class="text-gray-600 text-sm mb-3">
                                            <?php 
                                            if (strpos(strtolower($course['course_name']), 'physics') !== false || strpos(strtolower($course['course_name']), 'physical science') !== false) {
                                                echo 'Physics and chemistry concepts for matric success';
                                            } elseif (strpos(strtolower($course['course_name']), 'math') !== false) {
                                                echo 'Master algebra, calculus, and problem-solving techniques';
                                            } elseif (strpos(strtolower($course['course_name']), 'cat') !== false || strpos(strtolower($course['course_name']), 'computer') !== false) {
                                                echo 'Develop computer applications and technology skills';
                                            } elseif (strpos(strtolower($course['course_name']), 'english') !== false) {
                                                echo 'Enhance language proficiency and communication skills';
                                            } else {
                                                echo $index % 4 == 0 ? 'Physics and chemistry concepts for matric success' : 
                                                     ($index % 4 == 1 ? 'Master algebra, calculus, and problem-solving techniques' : 
                                                     ($index % 4 == 2 ? 'Develop computer applications and technology skills' : 
                                                     'Enhance language proficiency and communication skills'));
                                            }
                                            ?>
                                        </p>
                                        <div class="w-full bg-gray-200 rounded-full h-2.5 mb-3">
                                            <div class="bg-gold h-2.5 rounded-full progress-bar" style="width: <?php echo $course['progress']; ?>%"></div>
                                        </div>
                                        <div class="flex justify-between text-sm text-gray-600 mb-3">
                                            <span><?php echo $course['progress']; ?>% Complete</span>
                                            <span><?php echo $course['progress'] / 5; ?>/10 Topics</span>
                                        </div>
                                        <div class="flex justify-between items-center">
                                            <span class="text-xs text-gray-500"><?php echo $course['lessons_remaining']; ?> lessons remaining</span>
                                            <a href="course-content.php?course=<?php echo urlencode($course['course_name']); ?>" class="text-gold text-sm font-medium">Continue</a>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <!-- Right Column -->
                <div class="space-y-8">
                    <?php if (in_array('live_lessons', $features)): ?>
                    <!-- Upcoming Live Lessons -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy">Live Lessons</h2>
                            <a href="schedule.php" class="text-gold hover:underline">View Timetable</a>
                        </div>
                        <div class="space-y-4">
                            <?php if (empty($display_lessons)): ?>
                            <p class="text-sm text-gray-600">No upcoming live lessons. <a href="schedule.php" class="text-gold hover:underline">Check your timetable</a> for scheduled classes.</p>
                            <?php else: ?>
                            <?php foreach ($display_lessons as $lesson): ?>
                            <div class="p-3 border border-gray-200 rounded-lg">
                                <div class="flex justify-between items-start mb-2">
                                    <h3 class="font-medium text-navy"><?php echo htmlspecialchars($lesson['course_name']); ?> - <?php echo getEventTypeDisplay($lesson['event_source'], $lesson['event_type']); ?></h3>
                                    <span class="<?php echo $lesson['color']; ?> <?php echo $lesson['text_color']; ?> text-xs py-1 px-2 rounded-full"><?php echo $lesson['day']; ?></span>
                                </div>
                                <p class="text-sm text-gray-600 mb-2"><i class="far fa-clock mr-2"></i><?php echo $lesson['time']; ?> (SAST)</p>
                                <a href="<?php echo htmlspecialchars($lesson['link']); ?>" class="text-gold text-sm font-medium" target="_blank">Join Microsoft Teams</a>
                            </div>
                            <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php if (in_array('progress_tracking', $features) && !empty($courses)): ?>
                    <!-- Progress Analytics (from progress tracking) -->
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-4">
                            <h2 class="text-xl font-bold text-navy">Progress Analytics</h2>
                            <a href="progress-tracking.php" class="text-gold hover:underline">View Details</a>
                        </div>
                        <div class="h-64">
                            <canvas id="progressChart"></canvas>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <!-- Support Cases Section -->
            <div class="mt-8">
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex justify-between items-center mb-4">
                        <h2 class="text-xl font-bold text-navy">📋 Support Center</h2>
                    </div>
                    <div class="mb-6">
                        <p class="text-gray-600 mb-4">Need assistance? Log a support case and our team will help you promptly.</p>
                        <a href="log_case.php" class="bg-gold text-navy font-bold py-2 px-6 rounded-lg hover:bg-yellow-500 transition inline-block">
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
                                    <a href="view_case.php?id=<?= $case['id'] ?>" class="block hover:no-underline">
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
                                <a href="log_case.php" class="text-gold hover:underline font-medium">View All Cases →</a>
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
        // Toggle chapters visibility
        document.querySelectorAll('.toggle-chapters').forEach(button => {
            button.addEventListener('click', () => {
                const target = button.getAttribute('data-target');
                const chapters = document.getElementById(target);
                chapters.classList.toggle('active');
                const icon = button.querySelector('i');
                if (chapters.classList.contains('active')) {
                    icon.classList.remove('fa-chevron-down');
                    icon.classList.add('fa-chevron-up');
                } else {
                    icon.classList.remove('fa-chevron-up');
                    icon.classList.add('fa-chevron-down');
                }
            });
        });
        // Animate progress bars
        document.querySelectorAll('.progress-bar').forEach(bar => {
            const width = bar.style.width;
            bar.style.width = '0';
            setTimeout(() => { bar.style.width = width; }, 500);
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
                exam: 'clipboard-check'
            };
            return icons[type] || 'bell';
        }
        function getNotificationColor(type) {
            const colors = {
                general: 'gray-600',
                assignment: 'blue-600',
                live_lesson: 'green-600',
                exam: 'purple-600'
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
        fetchNotifications();
        setInterval(fetchNotifications, 30000);
        // Progress Chart
        if (document.getElementById('progressChart')) {
            const ctx = document.getElementById('progressChart').getContext('2d');
            new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: <?php echo json_encode(array_column($courses, 'course_name')); ?>,
                    datasets: [{
                        label: 'Current Progress (%)',
                        data: <?php echo json_encode(array_column($courses, 'progress')); ?>,
                        backgroundColor: 'rgba(251, 191, 36, 0.6)',
                        borderColor: 'rgb(251, 191, 36)',
                        borderWidth: 1
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            max: 100
                        }
                    }
                }
            });
        }
    </script>
</body>
</html>
