<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");
// Check if user is logged in and has 'parent' role
check_session();
if ($_SESSION['role'] !== 'parent') {
    header("Location: login.php");
    exit;
}
// Fetch parent details from financiers table and get names from students table
$parent_id = $_SESSION['user_id'];
try {
    $stmt = $pdo->prepare("SELECT f.*, s.financier_name, s.financier_relationship 
                           FROM financiers f 
                           INNER JOIN students s ON f.student_id = s.id 
                           WHERE f.id = :parent_id");
    $stmt->execute(['parent_id' => $parent_id]);
    $parent = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$parent) {
        session_destroy();
        header("Location: login.php");
        exit;
    }
    $parent_name = !empty($parent['financier_name']) ? $parent['financier_name'] : 'Parent';
    $initials = '';
    if (!empty($parent_name)) {
        $name_parts = explode(' ', $parent_name);
        $initials = strtoupper(substr($name_parts[0], 0, 1) . (isset($name_parts[1]) ? substr($name_parts[1], 0, 1) : substr($name_parts[0], 1, 1)));
    } else {
        $initials = 'P';
    }
    // Fetch child/children linked to this parent
    $stmt = $pdo->prepare("SELECT s.id, s.first_name, s.surname, s.email, s.package_selected
                           FROM students s 
                           INNER JOIN financiers f ON s.id = f.student_id 
                           WHERE f.id = :parent_id");
    $stmt->execute(['parent_id' => $parent_id]);
    $children = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $no_children = empty($children);
    if (!$no_children) {
        $selected_child = $children[0];
        $child_id = $selected_child['id'];
        $child_name = htmlspecialchars($selected_child['first_name'] . ' ' . $selected_child['surname']);
        $child_package = $selected_child['package_selected'];
         // === ADD SUBSCRIPTION CHECK - PUT IT RIGHT HERE ===
        $child_subscription_warning = get_subscription_warning($pdo, $selected_child['id']);
        $should_lock_content = $child_subscription_warning['should_lock'];
        $warning_message = $child_subscription_warning['warning_message'];
        $show_warning = $child_subscription_warning['show_warning'];
        
        // If content should be locked, restrict access
        if ($should_lock_content && basename($_SERVER['PHP_SELF']) !== 'package-info.php') {
            $lock_message = "Your child's subscription has expired and the grace period has ended. Please renew the subscription to access this content.";
            // Empty relevant data arrays
            if (isset($courses)) $courses = [];
            if (isset($mock_exams)) $mock_exams = [];
            if (isset($past_papers)) $past_papers = [];
        }
        // === END SUBSCRIPTION CHECK ===
        // Fetch enrolled courses
        $stmt = $pdo->prepare("SELECT c.id as course_id, c.course_name, e.progress, e.lessons_remaining 
                               FROM enrollments e 
                               INNER JOIN courses c ON e.course_id = c.id 
                               WHERE e.user_id = :child_id");
        $stmt->execute(['child_id' => $child_id]);
        $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // Fetch schedule (lectures + tutor sessions)
        $schedule = [];
        if (!empty($courses)) {
            $course_ids = array_column($courses, 'course_id');
            $placeholders = implode(',', array_fill(0, count($course_ids), '?'));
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
            $stmt->execute(array_merge($course_ids, [$child_id], $course_ids));
            $schedule = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        // Compute upcoming lessons
        $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $today = date('l');
        $upcoming_lessons = array_filter($schedule, function($event) use ($today, $days) {
            $event_day_index = array_search($event['day_of_week'], $days);
            $today_index = array_search($today, $days);
            return $event_day_index >= $today_index;
        });
        $upcoming_lessons_count = count($upcoming_lessons);
        // Past papers
        $past_papers = [];
        if (!empty($courses)) {
            $course_ids = implode(',', array_column($courses, 'course_id'));
            $stmt = $pdo->prepare("
                SELECT ep.title, ep.description, ep.file_link, ep.year, c.course_name 
                FROM exam_papers ep 
                JOIN courses c ON ep.course_id = c.id 
                WHERE ep.course_id IN ($course_ids) 
                ORDER BY ep.year DESC 
                LIMIT 3
            ");
            $stmt->execute();
            $past_papers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $assignments_due = array_sum(array_column($courses, 'lessons_remaining'));
        // Mock exams
        $mock_exams = [];
        if (!empty($courses)) {
            $course_ids = implode(',', array_column($courses, 'course_id'));
            $stmt = $pdo->prepare("SELECT me.id, me.course_id, me.title, me.description, mea.score, mea.completed_at 
                                   FROM mock_exams me 
                                   LEFT JOIN mock_exam_attempts mea ON me.id = mea.exam_id AND mea.user_id = :child_id 
                                   WHERE me.course_id IN ($course_ids) AND me.is_active = 1 
                                   ORDER BY me.created_at DESC LIMIT 3");
            $stmt->execute(['child_id' => $child_id]);
            $mock_exams = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        $courses = $live_lessons = $past_papers = $mock_exams = [];
        $assignments_due = $upcoming_lessons_count = 0;
    }
} catch (PDOException $e) {
    error_log("Database error: " . $e->getMessage());
    $error_message = "Unable to load dashboard data. Please try again later.";
}
// Announcements
$current_time = date('Y-m-d H:i:s');
try {
    $announcements_stmt = $pdo->prepare("
        SELECT title, message, created_at 
        FROM announcements 
        WHERE is_published = 1 
        AND JSON_CONTAINS(target_audience, '\"parent\"') 
        AND (scheduled_for IS NULL OR scheduled_for <= :current_time)
        ORDER BY created_at DESC 
        LIMIT 10
    ");
    $announcements_stmt->execute([':current_time' => $current_time]);
    $parent_announcements = $announcements_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Announcements query error: " . $e->getMessage());
    $parent_announcements = [];
}

// ✅ UPDATED: Fetch unread messages count
$unread_message_count = 0;
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as unread_count 
        FROM direct_messages 
        WHERE receiver_id = ? AND is_read = 0
    ");
    $stmt->execute([$parent_id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $unread_message_count = $result['unread_count'] ?? 0;
} catch (PDOException $e) {
    error_log("Error checking unread messages: " . $e->getMessage());
}

// ✅ UPDATED: Unread case updates - Exactly like teacher system
$unread_case_updates_count = 0;
try {
    $case_updates_result = $pdo->prepare("
        SELECT COUNT(*) as unread_count 
        FROM support_cases 
        WHERE student_id IN (
            SELECT student_id FROM financiers WHERE id = ?
        )
        AND logged_by_role = 'parent'
        AND (
            -- Case has been updated since parent last viewed it
            (last_viewed_by_parent IS NULL AND updated_at > created_at)
            OR 
            (last_viewed_by_parent IS NOT NULL AND updated_at > last_viewed_by_parent)
            OR
            -- Case has admin responses that parent hasn't seen
            EXISTS (
                SELECT 1 FROM case_responses cr 
                WHERE cr.case_id = support_cases.id 
                AND cr.user_type = 'Admin'
                AND (last_viewed_by_parent IS NULL OR cr.created_at > last_viewed_by_parent)
            )
        )
    ");
    $case_updates_result->execute([$parent_id]);
    $case_data = $case_updates_result->fetch(PDO::FETCH_ASSOC);
    $unread_case_updates_count = $case_data['unread_count'] ?? 0;
} catch (PDOException $e) {
    error_log("Error checking unread case updates: " . $e->getMessage());
}

// ✅ UPDATED: Calculate total notifications
$total_notifications = $unread_message_count + $unread_case_updates_count;

// ✅ UPDATED: Recent notifications (only unread for red dot)
$has_unread_notifications = false;
try {
    $notification_stmt = $pdo->prepare("SELECT id, message, created_at, is_read FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 10");
    $notification_stmt->execute([$parent_id]);
    $recent_notifications = $notification_stmt->fetchAll(PDO::FETCH_ASSOC);
    $has_unread_notifications = !empty(array_filter($recent_notifications, fn($n) => !$n['is_read']));
} catch (PDOException $e) {
    error_log("Error fetching notifications: " . $e->getMessage());
    $recent_notifications = [];
    $has_unread_notifications = false;
}

// Recent activity (mock exams + sample)
$recent_activity = [];
if (!empty($mock_exams)) {
    foreach ($mock_exams as $exam) {
        if ($exam['completed_at']) {
            $recent_activity[] = [
                'type' => 'exam',
                'title' => 'Completed Mock Exam',
                'details' => htmlspecialchars($exam['title']) . ' - Score: ' . number_format($exam['score'], 1) . '%',
                'time' => date('M j, Y', strtotime($exam['completed_at']))
            ];
        }
    }
}
// Add sample activities if needed
if (count($recent_activity) < 5) {
    $recent_activity[] = [
        'type' => 'assignment',
        'title' => 'Completed Assignment',
        'details' => 'Mathematics Exercise - Score: 85%',
        'time' => '2 hours ago'
    ];
    $recent_activity[] = [
        'type' => 'study',
        'title' => 'Studied Course Material',
        'details' => 'Completed reading assignment',
        'time' => 'Yesterday'
    ];
}
$subject_chapters = [
    'CAT' => ['Chapter 1: Introduction to Computers', 'Chapter 2: Word Processing', 'Chapter 3: Spreadsheets', 'Chapter 4: Databases', 'Chapter 5: Programming Basics', 'Chapter 6: Networking', 'Chapter 7: Internet Technologies', 'Chapter 8: System Analysis'],
    'English' => ['Chapter 1: Grammar Fundamentals', 'Chapter 2: Essay Writing', 'Chapter 3: Poetry Analysis', 'Chapter 4: Shakespeare Studies', 'Chapter 5: Comprehension Skills', 'Chapter 6: Creative Writing', 'Chapter 7: Language Structures', 'Chapter 8: Exam Preparation'],
    'Physical Science' => ['Chapter 1: Mechanics', 'Chapter 2: Waves, Sound and Light', 'Chapter 3: Electricity and Magnetism', 'Chapter 4: Matter and Materials', 'Chapter 5: Chemical Change', 'Chapter 6: Chemical Systems', 'Chapter 7: Reactions and Rates', 'Chapter 8: Organic Chemistry'],
    'Mathematics' => ['Chapter 1: Algebra and Equations', 'Chapter 2: Functions and Graphs', 'Chapter 3: Trigonometry', 'Chapter 4: Calculus', 'Chapter 5: Statistics and Probability', 'Chapter 6: Euclidean Geometry', 'Chapter 7: Analytical Geometry', 'Chapter 8: Financial Mathematics']
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Parent Dashboard - NovaTech FET College</title>
    <link rel="icon" type="image/png" sizes="128x128" href="Images/ChatGPT Image Nov 8, 2025, 11_25_13 AM.png">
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
        .notification-dot {
            position: absolute;
            top: -5px;
            right: -5px;
            width: 12px;
            height: 12px;
            background-color: #ef4444;
            border-radius: 50%;
        }
        .child-selector { max-height: 0; overflow: hidden; transition: max-height 0.3s ease-out; }
        .child-selector.active { max-height: 200px; }
        .chapter-list { max-height: 0; overflow: hidden; transition: max-height 0.3s ease-out; }
        .chapter-list.active { max-height: 500px; }
        .sidebar-notification {
            position: absolute;
            top: -2px;
            right: -2px;
            width: 18px;
            height: 18px;
            background-color: #ef4444;
            color: white;
            border-radius: 50%;
            font-size: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .scrollable-content {
            max-height: none;
            overflow-y: auto;
            padding-right: 8px;
        }
        .scrollable-content.has-scrollbar {
            max-height: 300px;
        }
        .scrollable-content-sm {
            max-height: none;
            overflow-y: auto;
            padding-right: 8px;
        }
        .scrollable-content-sm.has-scrollbar {
            max-height: 200px;
        }
        .scrollable-content::-webkit-scrollbar,
        .scrollable-content-sm::-webkit-scrollbar {
            width: 6px;
        }
        .scrollable-content::-webkit-scrollbar-track,
        .scrollable-content-sm::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 10px;
        }
        .scrollable-content::-webkit-scrollbar-thumb,
        .scrollable-content-sm::-webkit-scrollbar-thumb {
            background: #c1c1c1;
            border-radius: 10px;
        }
        .scrollable-content::-webkit-scrollbar-thumb:hover,
        .scrollable-content-sm::-webkit-scrollbar-thumb:hover {
            background: #a8a8a8;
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
    <div class="overlay" id="overlay"></div>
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
                        <h3 class="font-semibold"><?php echo htmlspecialchars($parent_name); ?></h3>
                        <p class="text-gold text-sm">Parent Portal</p>
                        <?php if (!empty($parent['financier_relationship'])): ?>
                        <p class="text-white text-xs opacity-80"><?php echo htmlspecialchars($parent['financier_relationship']); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!$no_children && count($children) > 1): ?>
                <div class="mt-4">
                    <button class="flex items-center justify-between w-full text-left text-sm text-white bg-white bg-opacity-10 rounded p-2" id="childSelector">
                        <span>Viewing: <?php echo $child_name; ?></span>
                        <i class="fas fa-chevron-down"></i>
                    </button>
                    <div id="childList" class="child-selector bg-white bg-opacity-5 rounded mt-2">
                        <?php foreach ($children as $child): 
                            $full_name = htmlspecialchars($child['first_name'] . ' ' . $child['surname']);
                        ?>
                        <button class="block w-full text-left text-sm text-white hover:bg-white hover:bg-opacity-10 p-2 rounded child-option" 
                                data-child-id="<?php echo $child['id']; ?>" data-child-name="<?php echo $full_name; ?>">
                            <?php echo $full_name; ?>
                        </button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <nav class="space-y-2">
                <a href="parent_dashboard.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold relative">
                    <i class="fas fa-home mr-3"></i><span>Dashboard</span>
                    <?php if ($total_notifications > 0): ?>
                    <span id="dashboardBadge" class="ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                        <?php echo $total_notifications; ?>
                    </span>
                    <?php endif; ?>
                </a>
                
                <a href="child-courses.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-book-open mr-3"></i><span>Enrolled Subjects</span>
                </a>
                <a href="child-timetable.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-calendar-alt mr-3"></i><span>Class Timetable</span>
                </a>
                <a href="exam-results.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-clipboard-check mr-3"></i><span>Exam Results</span>
                </a>
                <a href="parent-messages.php" class="relative flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                    <?php if ($unread_message_count > 0): ?>
                        <span id="messagesBadge" class="ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                            <?php echo $unread_message_count; ?>
                        </span>
                    <?php endif; ?>
                </a>
                <a href="parent_log_case.php" class="relative flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-user-check mr-3"></i><span>Log Cases</span>
                    <?php if ($unread_case_updates_count > 0): ?>
                        <span id="supportCasesBadge" class="ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow">
                            <?php echo $unread_case_updates_count; ?>
                        </span>
                    <?php endif; ?>
                </a>
                <a href="package-info.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-box mr-3"></i><span>Package Details</span>
                </a>
                <a href="parent_settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-cog mr-3"></i><span>Settings</span>
                </a>
                <a href="logout.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-sign-out-alt mr-3"></i><span>Logout</span>
                </a>
            </nav>
        </div>
    </div>
    <div class="md:ml-64">
        <header class="bg-white shadow-md">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars"></i></button>
                    <h1 class="text-xl font-bold text-navy">Parent Dashboard</h1>
                    <div class="flex items-center space-x-4">
                        <div class="relative">
                            <button id="notificationButton" class="text-navy relative">
                                <i class="fas fa-bell"></i>
                                <span id="notificationDot" class="notification-dot <?php echo $total_notifications > 0 ? '' : 'hidden'; ?>"></span>
                            </button>
                            <!-- ✅ UPDATED: Notification Dropdown - Exactly like teacher system -->
                            <div id="notificationDropdown" class="hidden absolute right-0 mt-2 w-80 bg-white rounded-lg shadow-lg z-50 max-h-96 overflow-y-auto">
                                <div class="p-4 border-b">
                                    <h3 class="text-lg font-semibold text-navy">Notifications</h3>
                                </div>
                                <div id="notificationList" class="divide-y">
                                    <?php if ($unread_message_count > 0): ?>
                                        <div class="p-4 hover:bg-gray-50 cursor-pointer" onclick="window.location.href='parent-messages.php'">
                                            <div class="flex items-start">
                                                <i class="fas fa-envelope text-blue-600 mr-3 mt-1"></i>
                                                <div>
                                                    <p class="text-sm text-gray-800">You have <?php echo $unread_message_count; ?> unread message(s)</p>
                                                    <p class="text-xs text-gray-500">Click to view messages</p>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <?php if ($unread_case_updates_count > 0): ?>
                                        <div class="p-4 hover:bg-gray-50 cursor-pointer" onclick="window.location.href='parent_log_case.php'">
                                            <div class="flex items-start">
                                                <i class="fas fa-headset text-green-600 mr-3 mt-1"></i>
                                                <div>
                                                    <p class="text-sm text-gray-800">You have <?php echo $unread_case_updates_count; ?> support case update(s)</p>
                                                    <p class="text-xs text-gray-500">Click to view support cases</p>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <?php if ($total_notifications === 0): ?>
                                        <p class="p-4 text-sm text-gray-600">No notifications</p>
                                    <?php endif; ?>
                                </div>
                                <div class="p-4 border-t text-center">
                                    <a href="parent-notifications.php" class="text-gold hover:underline text-sm">View All Notifications</a>
                                </div>
                            </div>
                        </div>
                        <div class="hidden md:flex items-center">
                            <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                            </div>
                            <span class="text-navy"><?php echo htmlspecialchars($parent_name); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </header>
        <main class="container mx-auto px-6 py-8">
            <!-- Dynamic Alert Banners - All gold -->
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
                    <a href="parent-messages.php" 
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
                    <a href="parent_log_case.php" 
                       class="bg-white text-yellow-600 px-6 py-3 rounded-lg font-bold hover:bg-opacity-90 transition shadow-lg">
                        <i class="fas fa-headset mr-2"></i>View Cases
                    </a>
                </div>
            </div>

            <!-- === ADD SUBSCRIPTION WARNING MESSAGES - JUST ADD THIS BLOCK === -->
            <?php if ($show_warning && !$should_lock_content): ?>
                <div class="mb-6 p-4 bg-yellow-100 border border-yellow-400 rounded-lg">
                    <div class="flex items-center">
                        <i class="fas fa-exclamation-triangle text-yellow-600 mr-3"></i>
                        <p class="text-yellow-800"><?php echo $warning_message; ?></p>
                    </div>
                </div>
            <?php endif; ?>
            
            <?php if ($should_lock_content): ?>
                <div class="text-center py-16">
                    <i class="fas fa-lock text-gray-400 text-6xl mb-6"></i>
                    <h3 class="text-2xl font-bold text-gray-700 mb-4">Dashboard Locked</h3>
                    <p class="text-gray-600 text-lg mb-6 max-w-md mx-auto">
                        Your child's subscription has expired and the grace period has ended. 
                        Please renew the subscription to access the dashboard and all learning content.
                    </p>
                    <a href="package-info.php" class="bg-red-600 text-white py-3 px-8 rounded-lg hover:bg-red-700 transition text-lg font-medium">
                        Renew Subscription Now
                    </a>
                </div>
            <?php else: ?>
            <!-- === END SUBSCRIPTION MESSAGES === -->
            <?php if (isset($error_message)): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-8">
                <p><?php echo $error_message; ?></p>
            </div>
            <?php endif; ?>
            <?php if ($no_children): ?>
            <div class="bg-white rounded-xl shadow-lg p-8 mb-8 text-center">
                <i class="fas fa-user-plus text-6xl text-gold mb-4"></i>
                <h2 class="text-2xl font-bold text-navy mb-4">No Children Linked</h2>
                <p class="text-gray-600 mb-6">Your parent account is not currently linked to any student accounts. Please contact the school administrator to link your child's account.</p>
                <a href="contact.php" class="bg-navy text-white font-bold py-2 px-6 rounded-lg hover:bg-opacity-90 transition">Contact Administrator</a>
            </div>
            <?php else: ?>
            <!-- ✅ UPDATED: Welcome Banner with Notification Alert - Exactly like teacher system -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8 dashboard-card">
                <div class="flex flex-col md:flex-row items-center justify-between">
                    <div>
                        <h2 class="text-2xl font-bold text-navy mb-2">Welcome back, <?php echo htmlspecialchars($parent_name); ?>!</h2>
                        <p class="text-gray-600">Monitoring <?php echo $child_name; ?>'s progress. 
                            <a href="child-timetable.php" class="text-gold hover:underline font-medium">
                                <?php echo $upcoming_lessons_count; ?> upcoming sessions this week.
                            </a>
                        </p>
                    </div>
                    <?php if ($total_notifications > 0): ?>
                    <div class="mt-4 md:mt-0">
                        <div class="bg-red-100 border border-red-300 rounded-lg p-3">
                            <div class="flex items-center">
                                <i class="fas fa-bell text-red-600 mr-2"></i>
                                <span class="text-red-700 font-medium">You have <?php echo $total_notifications; ?> new notification(s)</span>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    <div class="mt-4 md:mt-0 flex space-x-3">
                        
                        <a href="parent-messages.php" class="bg-navy text-white font-bold py-2 px-6 rounded-lg hover:bg-opacity-90 transition">Message Teachers</a>
                    </div>
                </div>
            </div>

            <!-- Announcements Section -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="text-xl font-bold text-navy">📢 College Announcements</h2>
                </div>
                <div class="scrollable-content <?php echo count($parent_announcements) > 2 ? 'has-scrollbar' : ''; ?>">
                    <div class="space-y-4">
                        <?php if (empty($parent_announcements)): ?>
                            <div class="text-center py-4 text-gray-500">
                                <i class="fas fa-bullhorn text-3xl mb-2 text-gray-300"></i>
                                <p>No announcements at the moment</p>
                                <p class="text-sm text-gray-400 mt-1">Important updates will appear here</p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($parent_announcements as $announcement): ?>
                                <div class="border-l-4 border-blue-500 pl-4 py-3 hover:bg-gray-50 rounded-r transition-colors">
                                    <div class="flex items-start justify-between">
                                        <div class="flex-1">
                                            <h3 class="font-semibold text-gray-900 text-lg mb-2"><?= htmlspecialchars($announcement['title']) ?></h3>
                                            <p class="text-gray-700 mb-2 leading-relaxed"><?= htmlspecialchars($announcement['message']) ?></p>
                                            <p class="text-xs text-gray-500">
                                                <i class="fas fa-clock mr-1"></i>
                                                <?= date('F j, Y \a\t g:i A', strtotime($announcement['created_at'])) ?>
                                            </p>
                                        </div>
                                        <div class="ml-4 flex-shrink-0">
                                            <span class="bg-blue-100 text-blue-800 text-xs px-2 py-1 rounded-full font-medium">
                                                <i class="fas fa-info-circle mr-1"></i>Update
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <div class="lg:col-span-2 space-y-8">
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy"><?php echo $child_name; ?>'s Progress Overview</h2>
                            <a href="child-progress.php" class="text-gold hover:underline">Detailed View</a>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <?php foreach ($courses as $course): ?>
                            <div>
                                <h3 class="font-semibold text-navy mb-3"><?php echo htmlspecialchars($course['course_name']); ?></h3>
                                <div class="w-full bg-gray-200 rounded-full h-2.5">
                                    <div class="bg-gold h-2.5 rounded-full progress-bar" style="width: <?php echo $course['progress']; ?>%"></div>
                                </div>
                                <div class="flex justify-between text-sm text-gray-600 mt-2">
                                    <span><?php echo $course['progress']; ?>% Complete</span>
                                    <span><?php echo intval($course['progress'] / 5); ?>/20 Topics</span>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy">Enrolled Subjects</h2>
                            <a href="child-courses.php" class="text-gold hover:underline">View All</a>
                        </div>
                        <div class="space-y-4">
                            <?php foreach ($courses as $index => $course): 
                                $course_name = htmlspecialchars($course['course_name']);
                                $chapters = isset($subject_chapters[$course_name]) ? $subject_chapters[$course_name] : [];
                            ?>
                            <div class="border border-gray-200 rounded-lg p-4 hover:shadow-md transition">
                                <div class="flex items-center justify-between mb-3">
                                    <div class="flex items-center">
                                        <div class="w-10 h-10 <?php echo $index % 4 == 0 ? 'bg-green-100' : ($index % 4 == 1 ? 'bg-red-100' : ($index % 4 == 2 ? 'bg-blue-100' : 'bg-yellow-100')); ?> rounded-lg flex items-center justify-center mr-3">
                                            <i class="fas <?php echo $index % 4 == 0 ? 'fa-computer text-green-600' : ($index % 4 == 1 ? 'fa-atom text-red-600' : ($index % 4 == 2 ? 'fa-calculator text-blue-600' : 'fa-book text-yellow-600')); ?>"></i>
                                        </div>
                                        <h3 class="font-semibold text-navy"><?php echo $course_name; ?></h3>
                                    </div>
                                    <button class="text-gold toggle-chapters" data-target="chapters-<?php echo $index; ?>">
                                        <i class="fas fa-chevron-down"></i>
                                    </button>
                                </div>
                                <p class="text-gray-600 text-sm mb-3">
                                    <?php 
                                    $descriptions = [
                                        'CAT' => 'Computer Applications Technology covering software and programming',
                                        'English' => 'English language and literature studies',
                                        'Physical Science' => 'Physics and Chemistry for matric preparation',
                                        'Mathematics' => 'Mathematics curriculum covering all Grade 12 topics'
                                    ];
                                    echo $descriptions[$course_name] ?? 'Course curriculum and materials';
                                    ?>
                                </p>
                                <div id="chapters-<?php echo $index; ?>" class="chapter-list">
                                    <h4 class="text-sm font-medium text-navy mb-2">Course Chapters:</h4>
                                    <ul class="text-sm text-gray-600 space-y-1 mb-3">
                                        <?php foreach ($chapters as $chapter): ?>
                                        <li class="flex items-center">
                                            <i class="fas fa-bookmark text-gold mr-2 text-xs"></i>
                                            <?php echo $chapter; ?>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                                <div class="flex justify-between items-center">
                                    <span class="text-xs text-gray-500"><?php echo $course['lessons_remaining']; ?> lessons remaining</span>
                                    <div class="text-right">
                                        <span class="text-sm text-gold font-medium"><?php echo $course['progress']; ?>%</span>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h2 class="text-xl font-bold text-navy mb-6">Recent Activity</h2>
                        <div class="scrollable-content-sm <?php echo count($recent_activity) > 2 ? 'has-scrollbar' : ''; ?>">
                            <div class="space-y-4">
                                <?php foreach ($recent_activity as $activity): ?>
                                <div class="flex items-center p-3 border border-gray-200 rounded-lg">
                                    <div class="w-10 h-10 <?php echo $activity['type'] === 'exam' ? 'bg-green-100' : ($activity['type'] === 'assignment' ? 'bg-green-100' : 'bg-purple-100'); ?> rounded-lg flex items-center justify-center mr-3">
                                        <i class="fas <?php echo $activity['type'] === 'exam' ? 'fa-clipboard-check text-green-600' : ($activity['type'] === 'assignment' ? 'fa-check-circle text-green-600' : 'fa-book text-purple-600'); ?>"></i>
                                    </div>
                                    <div>
                                        <h3 class="font-medium text-navy"><?php echo $activity['title']; ?></h3>
                                        <p class="text-sm text-gray-600"><?php echo $activity['details']; ?></p>
                                        <p class="text-xs text-gray-500"><?php echo $activity['time']; ?></p>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="space-y-8">
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <h2 class="text-xl font-bold text-navy mb-6">Quick Stats</h2>
                        <div class="space-y-4">
                            <div class="flex justify-between items-center">
                                <span class="text-gray-600">Subjects Enrolled</span>
                                <span class="font-bold text-navy"><?php echo count($courses); ?></span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-gray-600">Average Progress</span>
                                <span class="font-bold text-gold"><?php echo empty($courses) ? 0 : round(array_sum(array_column($courses, 'progress')) / count($courses)); ?>%</span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-gray-600">Exercises Due</span>
                                <span class="font-bold text-navy"><?php echo $assignments_due; ?></span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-gray-600">Upcoming Sessions</span>
                                <span class="font-bold text-navy"><?php echo $upcoming_lessons_count; ?></span>
                            </div>
                        </div>
                    </div>
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy">Recent Notifications</h2>
                        </div>
                        <div class="scrollable-content-sm <?php echo count($recent_notifications) > 2 ? 'has-scrollbar' : ''; ?>">
                            <div class="space-y-3">
                                <?php if (empty($recent_notifications)): ?>
                                    <p class="text-sm text-gray-600 text-center py-2">No new notifications</p>
                                <?php else: ?>
                                    <?php foreach ($recent_notifications as $notification): ?>
                                        <div class="p-3 border border-gray-200 rounded-lg bg-blue-50">
                                            <p class="text-sm text-gray-800"><?php echo htmlspecialchars($notification['message']); ?></p>
                                            <p class="text-xs text-gray-500 mt-1"><?php echo date('M d, h:i A', strtotime($notification['created_at'])); ?></p>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy">Upcoming Sessions</h2>
                            <a href="child-timetable.php" class="text-gold hover:underline">Full Schedule</a>
                        </div>
                        <div class="space-y-4">
                            <?php if (empty($upcoming_lessons)): ?>
                            <p class="text-sm text-gray-600">No upcoming sessions this week.</p>
                            <?php else: ?>
                            <?php foreach (array_slice($upcoming_lessons, 0, 3) as $lesson): ?>
                            <div class="p-3 border border-gray-200 rounded-lg">
                                <div class="flex justify-between items-start mb-2">
                                    <h3 class="font-medium text-navy"><?php echo htmlspecialchars($lesson['course_name']); ?></h3>
                                    <span class="text-xs bg-gray-100 text-gray-800 py-1 px-2 rounded-full">
                                        <?php echo $lesson['event_source'] === 'tutor' ? 'TUTOR' : 'LECTURE'; ?>
                                    </span>
                                </div>
                                <p class="text-sm text-gray-600">
                                    <i class="fas fa-calendar-day mr-1"></i><?php echo $lesson['day_of_week']; ?> • 
                                    <i class="fas fa-clock mr-1"></i><?php echo date('h:i A', strtotime($lesson['start_time'])) . ' - ' . date('h:i A', strtotime($lesson['end_time'])); ?>
                                </p>
                                <?php if ($lesson['teacher_first_name']): ?>
                                    <p class="text-xs text-gray-500 mt-1">
                                        <i class="fas fa-user mr-1"></i>with <?php echo htmlspecialchars($lesson['teacher_first_name'] . ' ' . $lesson['teacher_last_name']); ?>
                                    </p>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                        <div class="flex justify-between items-center mb-6">
                            <h2 class="text-xl font-bold text-navy">Recent Exam Results</h2>
                            <a href="exam-results.php" class="text-gold hover:underline">View All</a>
                        </div>
                        <div class="space-y-4">
                            <?php if (empty($mock_exams)): ?>
                            <p class="text-sm text-gray-600">No exam results available.</p>
                            <?php else: ?>
                            <?php foreach ($mock_exams as $exam): ?>
                            <div class="p-3 border border-gray-200 rounded-lg">
                                <h3 class="font-medium text-navy mb-2"><?php echo htmlspecialchars($exam['title']); ?></h3>
                                <div class="flex justify-between items-center">
                                    <span class="text-sm text-gray-600">
                                        <?php if ($exam['completed_at']): ?>
                                            Score: <?php echo number_format($exam['score'], 1); ?>%
                                        <?php else: ?>
                                            Not Attempted
                                        <?php endif; ?>
                                    </span>
                                    <?php if ($exam['completed_at']): ?>
                                        <span class="text-xs <?php echo $exam['score'] >= 80 ? 'text-green-600 bg-green-100' : ($exam['score'] >= 60 ? 'text-yellow-600 bg-yellow-100' : 'text-red-600 bg-red-100'); ?> py-1 px-2 rounded-full">
                                            <?php echo $exam['score'] >= 80 ? 'Excellent' : ($exam['score'] >= 60 ? 'Good' : 'Needs Work'); ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </main>
    </div>
    <script>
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
            document.querySelectorAll('.child-option').forEach(option => {
                option.addEventListener('click', () => {
                    const childId = option.getAttribute('data-child-id');
                    const childName = option.getAttribute('data-child-name');
                    childSelector.querySelector('span').textContent = 'Viewing: ' + childName;
                    document.getElementById('childList').classList.remove('active');
                    childSelector.querySelector('i').classList.remove('fa-chevron-up');
                    childSelector.querySelector('i').classList.add('fa-chevron-down');
                    alert('Switching to view ' + childName + "'s progress. In a real application, this would update the dashboard.");
                });
            });
        }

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

        // ✅ UPDATED: Notification dropdown toggle - Exactly like teacher system
        document.getElementById('notificationButton').addEventListener('click', function(e) {
            e.stopPropagation();
            const dropdown = document.getElementById('notificationDropdown');
            dropdown.classList.toggle('hidden');
        });

        // Close dropdown when clicking outside
        document.addEventListener('click', function() {
            document.getElementById('notificationDropdown').classList.add('hidden');
        });

        // Prevent dropdown from closing when clicking inside
        document.getElementById('notificationDropdown').addEventListener('click', function(e) {
            e.stopPropagation();
        });

        document.addEventListener('DOMContentLoaded', () => {
            const progressBars = document.querySelectorAll('.progress-bar');
            progressBars.forEach(bar => {
                const width = bar.style.width;
                bar.style.width = '0';
                setTimeout(() => {
                    bar.style.width = width;
                }, 300);
            });
        });

        // ✅ UPDATED: Function to update notification badges and alerts - Exactly like teacher system
        function updateNotifications(data) {
            if (data.error) {
                console.error('Error fetching notifications:', data.error);
                return;
            }

            const counts = data.counts || {};
            const messagesCount = counts.messages || 0;
            const supportCasesCount = counts.support_cases || 0;
            const totalNotifications = messagesCount + supportCasesCount;

            // Update dashboard badge
            const dashboardBadge = document.getElementById('dashboardBadge');
            if (totalNotifications > 0) {
                if (!dashboardBadge) {
                    const dashboardLink = document.querySelector('a[href="parent_dashboard.php"]');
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
                    const messagesLink = document.querySelector('a[href="parent-messages.php"]');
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
                    const supportCasesLink = document.querySelector('a[href="parent_log_case.php"]');
                    const badge = document.createElement('span');
                    badge.id = 'supportCasesBadge';
                    badge.className = 'ml-auto bg-gold text-navy text-xs px-2 py-1 rounded-full animate-pulse-slow';
                    supportCasesLink.appendChild(badge);
                }
                document.getElementById('supportCasesBadge').textContent = supportCasesCount;
            } else if (supportCasesBadge) {
                supportCasesBadge.remove();
            }

            // Update notification dot
            const notificationDot = document.getElementById('notificationDot');
            if (totalNotifications > 0) {
                if (notificationDot) {
                    notificationDot.classList.remove('hidden');
                }
            } else if (notificationDot) {
                notificationDot.classList.add('hidden');
            }

            // Update alert banners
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
            fetch('parent_get_notifications.php')
                .then(response => response.json())
                .then(data => {
                    updateNotifications(data);
                })
                .catch(error => {
                    console.error('Error refreshing notifications:', error);
                });
        }

        // Initial fetch and periodic updates
        fetch('parent_get_notifications.php')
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