<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Set timezone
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

// Define package features
$package_features = [
    'Basic' => [
        'subjects' => 1,
        'features' => ['courses', 'past_papers']
    ],
    'Standard' => [
        'subjects' => 2,
        'features' => ['courses', 'past_papers', 'live_lessons', 'progress_tracking']
    ],
    'Premium' => [
        'subjects' => 4,
        'features' => ['courses', 'past_papers', 'live_lessons', 'progress_tracking', 'mock_exams', 'social_forums']
    ]
];
$package = $user['package_selected'] ?? 'Basic';
$max_subjects = $package_features[$package]['subjects'] ?? 1;
$features = $package_features[$package]['features'] ?? ['courses', 'past_papers'];

// Fetch enrolled courses for sidebar and validation
$courses = [];
try {
    $stmt = $pdo->prepare("SELECT course_id, course_name FROM enrollments WHERE user_id = :user_id LIMIT :max_subjects");
    $stmt->bindValue('user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindValue('max_subjects', $max_subjects, PDO::PARAM_INT);
    $stmt->execute();
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching enrollments for user $user_id: " . $e->getMessage());
    $courses = [];
}

// Fetch timetable (lectures only with Teams links)
$schedule = [];
try {
    $course_ids = array_column($courses, 'course_id');
    if (!empty($course_ids)) {
        $placeholders = implode(',', array_fill(0, count($course_ids), '?'));
        
        // Get teacher information for each scheduled lecture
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
    }
} catch (PDOException $e) {
    error_log("Error fetching schedule for user $user_id: " . $e->getMessage());
    $schedule = [];
}

// Function to get pastel color for course
function getCourseColor($course_name, $event_source) {
    if ($event_source === 'tutor') {
        return 'pastel-grey';
    }
    
    $colors = [
        'Mathematics' => 'pastel-blue',
        'CAT' => 'pastel-green', 
        'English' => 'pastel-yellow',
        'Physical Science' => 'pastel-red'
    ];
    return $colors[$course_name] ?? 'pastel-grey';
}

// Function to get border color for course
function getCourseBorderColor($course_name, $event_source) {
    if ($event_source === 'tutor') {
        return 'border-gray-300';
    }
    
    $colors = [
        'Mathematics' => 'border-blue-300',
        'CAT' => 'border-green-300',
        'English' => 'border-yellow-300',
        'Physical Science' => 'border-red-300'
    ];
    return $colors[$course_name] ?? 'border-gray-300';
}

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
    <title>Timetable - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --navy: #1e3a6c;
            --gold: #fbbf24;
            --beige: #f5f5dc;
            --pastel-blue: #dbeafe;
            --pastel-green: #dcfce7;
            --pastel-yellow: #fef9c3;
            --pastel-red: #fee2e2;
            --pastel-grey: #f3f4f6;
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
        .timetable-cell { min-height: 100px; border: 1px solid #e5e7eb; padding: 0.5rem; font-size: 0.75rem; }
        .timetable-header { background-color: var(--navy); color: white; }
        .pastel-blue { background-color: var(--pastel-blue); border-color: #93c5fd; }
        .pastel-green { background-color: var(--pastel-green); border-color: #86efac; }
        .pastel-yellow { background-color: var(--pastel-yellow); border-color: #fde047; }
        .pastel-red { background-color: var(--pastel-red); border-color: #fca5a5; }
        .pastel-grey { background-color: var(--pastel-grey); border-color: #d1d5db; }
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
                    <h1 class="text-xl font-bold text-navy">My Timetable</h1>
                    <div class="flex items-center space-x-4">
                        <div class="relative">
                            <button id="notificationButton" class="text-navy relative">
                                <i class="fas fa-bell text-xl"></i>
                                <span id="notificationDot" class="notification-dot hidden"></span>
                            </button>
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

        <!-- Timetable Content -->
        <main class="container mx-auto px-6 py-4">
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <!-- Timetable -->
                <div class="lg:col-span-2 bg-white rounded-xl shadow-lg p-4 dashboard-card">
                    <h2 class="text-lg font-bold text-navy mb-4">Weekly Lecture Schedule</h2>
                    
                    <?php if (empty($courses)): ?>
                        <p class="text-gray-600 text-sm">No courses enrolled. Please enroll in courses to see your timetable.</p>
                    <?php elseif (empty($schedule)): ?>
                        <p class="text-gray-600 text-sm">No schedule entries available for your enrolled subjects (<?php echo implode(', ', array_column($courses, 'course_name')); ?>).</p>
                    <?php else: ?>
                        <div class="overflow-x-auto">
                            <table class="w-full border-collapse border border-gray-200">
                                <thead>
                                    <tr class="timetable-header">
                                        <th class="timetable-cell text-center py-2">Time</th>
                                        <th class="timetable-cell text-center">Monday</th>
                                        <th class="timetable-cell text-center">Tuesday</th>
                                        <th class="timetable-cell text-center">Wednesday</th>
                                        <th class="timetable-cell text-center">Thursday</th>
                                        <th class="timetable-cell text-center">Friday</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $time_slots = [
                                        '08:00' => '08:00 - 09:30',
                                        '09:00' => '09:00 - 10:30',
                                        '10:00' => '10:00 - 11:30', 
                                        '11:00' => '11:00 - 12:30',
                                        '13:00' => '13:00 - 14:30',
                                        '14:00' => '14:00 - 15:30'
                                    ];
                                    $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
                                    
                                    foreach ($time_slots as $start_time => $time_range): ?>
                                    <tr>
                                        <td class="timetable-cell border-r text-center font-semibold bg-gray-50"><?php echo $time_range; ?></td>
                                        <?php foreach ($days as $day): ?>
                                            <td class="timetable-cell">
                                                <?php foreach ($schedule as $event): ?>
                                                    <?php if ($event['day_of_week'] == $day && date('H:i', strtotime($event['start_time'])) == $start_time): ?>
                                                        <?php
                                                        $color_class = getCourseColor($event['course_name'], $event['event_source']);
                                                        $border_class = getCourseBorderColor($event['course_name'], $event['event_source']);
                                                        $event_type_display = getEventTypeDisplay($event['event_source'], $event['event_type']);
                                                        ?>
                                                        <div class="mb-2 p-2 rounded border-l-4 <?php echo $color_class; ?> <?php echo $border_class; ?>">
                                                            <strong><?php echo htmlspecialchars($event['course_name']); ?></strong><br>
                                                            <small class="font-medium"><?php echo $event_type_display; ?></small><br>
                                                            <?php if ($event['teacher_first_name']): ?>
                                                                <small>with <?php echo htmlspecialchars($event['teacher_first_name'] . ' ' . $event['teacher_last_name']); ?></small><br>
                                                            <?php endif; ?>
                                                            <small><?php echo date('h:i A', strtotime($event['start_time'])) . ' - ' . date('h:i A', strtotime($event['end_time'])); ?></small>
                                                            <?php if (!empty($event['teams_link'])): ?>
                                                                <br>
                                                                <a href="<?php echo htmlspecialchars($event['teams_link']); ?>" 
                                                                   class="inline-flex items-center text-xs px-2 py-1  mt-1 hover:bg-opacity-80 transition" 
                                                                   target="_blank">
                                                                    <i class="fas fa-video mr-1"></i> Join Teams
                                                                </a>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                <?php endforeach; ?>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Upcoming Classes -->
                <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card">
                    <h2 class="text-lg font-bold text-navy mb-4">Upcoming Lectures</h2>
                    <?php
                    $today = date('l');
                    $upcoming_classes = array_filter($schedule, function($event) use ($today) {
                        $event_day_index = array_search($event['day_of_week'], ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']);
                        $today_index = array_search($today, ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']);
                        return $event_day_index >= $today_index;
                    });
                    
                    if (empty($upcoming_classes)): ?>
                        <p class="text-gray-600 text-sm">No upcoming lectures this week.</p>
                    <?php else: ?>
                        <div class="space-y-3">
                            <?php foreach ($upcoming_classes as $class): ?>
                                <?php
                                $color_class = getCourseColor($class['course_name'], $class['event_source']);
                                $border_class = getCourseBorderColor($class['course_name'], $class['event_source']);
                                $event_type_display = getEventTypeDisplay($class['event_source'], $class['event_type']);
                                ?>
                                <div class="border-l-4 pl-4 py-3 <?php echo $color_class; ?>">
                                    <div class="flex justify-between items-start">
                                        <div class="flex-1">
                                            <div class="flex items-center mb-1">
                                                <span class="font-semibold text-navy mr-2"><?php echo htmlspecialchars($class['course_name']); ?></span>
                                                <span class="text-xs bg-white px-2 py-1 rounded border <?php echo $border_class; ?>">
                                                    <?php echo $event_type_display; ?>
                                                </span>
                                            </div>
                                            <p class="text-sm text-gray-600">
                                                <i class="fas fa-calendar-day mr-1"></i><?php echo $class['day_of_week']; ?> • 
                                                <i class="fas fa-clock mr-1"></i><?php echo date('h:i A', strtotime($class['start_time'])) . ' - ' . date('h:i A', strtotime($class['end_time'])); ?>
                                            </p>
                                            <?php if ($class['teacher_first_name']): ?>
                                                <p class="text-xs text-gray-500">
                                                    <i class="fas fa-user mr-1"></i>with <?php echo htmlspecialchars($class['teacher_first_name'] . ' ' . $class['teacher_last_name']); ?>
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
                    <?php endif; ?>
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
    </script>
</body>
</html>