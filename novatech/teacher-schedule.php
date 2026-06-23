<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Set timezone
date_default_timezone_set('Africa/Johannesburg');

// Check if user is logged in and has 'teacher' role
check_session();
if ($_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

// Fetch teacher details
$teacher_id = $_SESSION['user_id'];
try {
    $stmt = $pdo->prepare("SELECT first_name, last_name, tutor_subjects FROM users WHERE id = :teacher_id");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$teacher) {
        error_log("Teacher $teacher_id not found in users table");
        session_destroy();
        header("Location: login.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching teacher $teacher_id: " . $e->getMessage());
    session_destroy();
    header("Location: login.php");
    exit;
}

// Get teacher's subjects
$teacher_subjects = json_decode($teacher['tutor_subjects'] ?? '[]', true);
$username = htmlspecialchars($teacher['first_name'] . ' ' . $teacher['last_name']);
$initials = strtoupper(substr($teacher['first_name'], 0, 1) . substr($teacher['last_name'], 0, 1));

// Fetch assigned students and their courses
$assigned_courses = [];
try {
    $stmt = $pdo->prepare("
        SELECT DISTINCT c.id as course_id, c.course_name 
        FROM student_teacher_assignments sta 
        JOIN courses c ON sta.course_id = c.id 
        WHERE sta.teacher_id = :teacher_id
    ");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $assigned_courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching assigned courses for teacher $teacher_id: " . $e->getMessage());
    $assigned_courses = [];
}

// Fetch teacher's timetable (lectures only)
$teacher_schedule = [];
try {
    $course_ids = array_column($assigned_courses, 'course_id');
    if (!empty($course_ids)) {
        $placeholders = implode(',', array_fill(0, count($course_ids), '?'));
        
        // Get fixed schedules for teacher's courses (lectures only)
        $stmt = $pdo->prepare("
            SELECT s.course_id, s.course_name, s.day_of_week, s.start_time, s.end_time, 
                   s.event_type, s.teams_link, 'fixed' AS event_source,
                   GROUP_CONCAT(DISTINCT sta.student_id) as student_ids,
                   COUNT(DISTINCT sta.student_id) as student_count
            FROM schedules s
            LEFT JOIN student_teacher_assignments sta ON s.course_id = sta.course_id AND sta.teacher_id = ?
            WHERE s.course_id IN ($placeholders) AND s.event_type = 'lecture'
            GROUP BY s.id, s.course_id, s.day_of_week, s.start_time, s.end_time
            ORDER BY FIELD(s.day_of_week, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), s.start_time
        ");
        $stmt->execute(array_merge([$teacher_id], $course_ids));
        $teacher_schedule = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    error_log("Error fetching teacher schedule for teacher $teacher_id: " . $e->getMessage());
    $teacher_schedule = [];
}

// Fetch tutor sessions
$tutor_sessions = [];
try {
    $stmt = $pdo->prepare("
        SELECT tr.course_id, c.course_name, tr.scheduled_day as day_of_week, 
               tr.scheduled_start_time as start_time, tr.scheduled_end_time as end_time,
               'tutor' as event_type, tr.teams_link, 'tutor' AS event_source,
               s.first_name, s.surname, tr.specific_topics, tr.learning_goals
        FROM tutor_requests tr
        JOIN courses c ON tr.course_id = c.id
        JOIN students s ON tr.student_id = s.id
        WHERE tr.assigned_tutor_id = :teacher_id AND tr.status = 'approved'
        ORDER BY FIELD(tr.scheduled_day, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), tr.scheduled_start_time
    ");
    $stmt->execute(['teacher_id' => $teacher_id]);
    $tutor_sessions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching tutor sessions for teacher $teacher_id: " . $e->getMessage());
    $tutor_sessions = [];
}

// Combine schedules
$full_schedule = array_merge($teacher_schedule, $tutor_sessions);

// Sort the combined schedule
usort($full_schedule, function($a, $b) {
    $days_order = ['Monday' => 1, 'Tuesday' => 2, 'Wednesday' => 3, 'Thursday' => 4, 'Friday' => 5, 'Saturday' => 6, 'Sunday' => 7];
    $day_compare = $days_order[$a['day_of_week']] - $days_order[$b['day_of_week']];
    if ($day_compare !== 0) return $day_compare;
    return strtotime($a['start_time']) - strtotime($b['start_time']);
});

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
    <title>Teacher Timetable - NovaTech FET College</title>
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
        .schedule-item { margin-bottom: 0.25rem; padding: 0.5rem; border-radius: 0.5rem; border-left: 4px solid; font-size: 0.7rem; }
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
                        <p class="text-gold text-sm"><?php echo !empty($teacher_subjects) ? implode(', ', $teacher_subjects) : 'No subjects assigned'; ?></p>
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
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars text-xl"></i></button>
                    <h1 class="text-xl font-bold text-navy">Teacher Timetable</h1>
                    <div class="flex items-center space-x-4">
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
            <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card mb-6">
                <h2 class="text-lg font-bold text-navy mb-4">Weekly Teaching Schedule</h2>
                
                <?php if (empty($assigned_courses)): ?>
                    <p class="text-gray-600 text-sm">No teaching assignments found. You will see your timetable here once you are assigned to courses.</p>
                <?php elseif (empty($full_schedule)): ?>
                    <p class="text-gray-600 text-sm">No schedule entries available for your assigned subjects (<?php echo implode(', ', array_column($assigned_courses, 'course_name')); ?>).</p>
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
                                            <?php foreach ($full_schedule as $event): ?>
                                                <?php if ($event['day_of_week'] == $day && date('H:i', strtotime($event['start_time'])) == $start_time): ?>
                                                    <?php
                                                    $color_class = getCourseColor($event['course_name'], $event['event_source']);
                                                    $event_type_display = getEventTypeDisplay($event['event_source'], $event['event_type']);
                                                    ?>
                                                    <div class="schedule-item <?php echo $color_class; ?>">
                                                        <strong><?php echo htmlspecialchars($event['course_name']); ?></strong><br>
                                                        <small class="font-medium"><?php echo $event_type_display; ?></small><br>
                                                        <?php if ($event['event_source'] == 'tutor' && isset($event['first_name'])): ?>
                                                            <small>with <?php echo htmlspecialchars($event['first_name'] . ' ' . $event['surname']); ?></small><br>
                                                        <?php elseif (isset($event['student_count'])): ?>
                                                            <small><?php echo $event['student_count']; ?> students</small><br>
                                                        <?php endif; ?>
                                                        <small><?php echo date('h:i A', strtotime($event['start_time'])) . ' - ' . date('h:i A', strtotime($event['end_time'])); ?></small>
                                                        <?php if (!empty($event['teams_link'])): ?>
                                                            <br>
                                                            <a href="<?php echo htmlspecialchars($event['teams_link']); ?>" 
                                                               class="inline-flex items-center text-xs px-2 py-1 mt-1 hover:bg-opacity-80 transition" 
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

            <!-- Upcoming Classes Section -->
            <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card">
                <h2 class="text-lg font-bold text-navy mb-4">Upcoming Lectures This Week</h2>
                <?php
                $today = date('l');
                $upcoming_classes = array_filter($full_schedule, function($event) use ($today) {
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
                            $event_type_display = getEventTypeDisplay($class['event_source'], $class['event_type']);
                            ?>
                            <div class="border-l-4 pl-4 py-3 <?php echo $color_class; ?>">
                                <div class="flex justify-between items-start">
                                    <div class="flex-1">
                                        <div class="flex items-center mb-1">
                                            <span class="font-semibold text-navy mr-2"><?php echo htmlspecialchars($class['course_name']); ?></span>
                                            <span class="text-xs bg-white px-2 py-1 rounded border <?php echo $color_class === 'pastel-grey' ? 'border-gray-300' : 'border-current'; ?>">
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
    </script>
</body>
</html>