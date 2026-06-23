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
// Fetch user details
$user_id = $_SESSION['user_id'];
try {
    $stmt = $pdo->prepare("SELECT first_name, package_selected FROM students WHERE id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        session_destroy();
        header("Location: login.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching student: " . $e->getMessage());
    session_destroy();
    header("Location: login.php");
    exit;
}

// Get user's initials for avatar
$username = htmlspecialchars($user['first_name']);
$initials = strtoupper(substr($username, 0, 2));
$package = $user['package_selected'] ?? 'Basic';

// Define package features and subject limits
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
        'features' => ['courses', 'past_papers', 'live_lessons', 'progress_tracking', 'mock_exams', 'social_forums', 'tutor_support']
    ]
];

$max_subjects = $package_features[$package]['subjects'] ?? 1;
$features = $package_features[$package]['features'] ?? ['courses', 'past_papers'];

// Fetch enrolled courses (limited by package)
$courses = [];
try {
    $stmt = $pdo->prepare("SELECT course_id, course_name, progress, lessons_remaining FROM enrollments WHERE user_id = :user_id LIMIT :max_subjects");
    $stmt->bindValue('user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindValue('max_subjects', $max_subjects, PDO::PARAM_INT);
    $stmt->execute();
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching enrollments: " . $e->getMessage());
}

// Fetch tutor requests count for the student
$pending_tutor_requests = 0;
$approved_sessions = 0;
if (in_array('tutor_support', $features)) {
    try {
        $stmt = $pdo->prepare("
            SELECT status, COUNT(*) as count 
            FROM tutor_requests 
            WHERE student_id = :student_id 
            GROUP BY status
        ");
        $stmt->execute(['student_id' => $user_id]);
        $status_counts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($status_counts as $status_count) {
            if ($status_count['status'] === 'pending') {
                $pending_tutor_requests = $status_count['count'];
            } elseif ($status_count['status'] === 'approved') {
                $approved_sessions = $status_count['count'];
            }
        }
    } catch (PDOException $e) {
        error_log("Error fetching tutor request counts: " . $e->getMessage());
    }
}

// Fetch mock exams for enrolled courses
$mock_exams = [];
if (in_array('mock_exams', $features) && !empty($courses)) {
    $course_ids = implode(',', array_column($courses, 'course_id'));
    if ($course_ids) {
        try {
            $stmt = $pdo->prepare("
                SELECT me.id, me.course_id, me.title, me.description, mea.score, mea.completed_at, c.course_name 
                FROM mock_exams me 
                JOIN courses c ON me.course_id = c.id 
                LEFT JOIN mock_exam_attempts mea ON me.id = mea.exam_id AND mea.user_id = :user_id 
                WHERE me.course_id IN ($course_ids) AND me.is_active = 1 
                ORDER BY me.created_at DESC LIMIT 3
            ");
            $stmt->execute(['user_id' => $user_id]);
            $mock_exams = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("Error fetching mock exams for user $user_id: " . $e->getMessage());
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Subjects - NovaTech FET College</title>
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
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .progress-bar { transition: width 1s ease-in-out; }
        .notification-dot { position: absolute; top: -5px; right: -5px; width: 12px; height: 12px; background-color: #ef4444; border-radius: 50%; }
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
                    <h1 class="text-xl font-bold text-navy">My Subjects</h1>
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

        <!-- My Courses Content -->
        <main class="container mx-auto px-6 py-8">
            

            <!-- My Subjects Section -->
            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card mb-8">
                <!-- Single header section with tutor button -->
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-bold text-navy">My Subjects</h2>
                    <div class="flex space-x-4">
						
                    </div>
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
                                            echo $index % 4 == 0 ? 'bg-red-100' : ($index % 4 == 1 ? 'bg-blue-100' : ($index % 4 == 2 ? 'bg-green-100' : 'bg-blue-100'));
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
                                                echo $index % 4 == 0 ? 'fa-atom text-red-600' : ($index % 4 == 1 ? 'fa-calculator text-blue-600' : ($index % 4 == 2 ? 'fa-computer text-green-600' : 'fa-book-open text-blue-600'));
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

            <!-- Mock Exams Section - Now placed under My Subjects -->
            <?php if (in_array('mock_exams', $features) && !empty($courses)): ?>
            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-bold text-navy">Mock Exams</h2>
                    <a href="review-exams.php" class="text-gold hover:underline">View All</a>
                </div>
                <div class="space-y-4">
                    <?php if (empty($mock_exams)): ?>
                    <p class="text-sm text-gray-600">No mock exams available for your enrolled courses.</p>
                    <?php else: ?>
                    <?php foreach ($mock_exams as $exam): ?>
                    <div class="p-4 border border-gray-200 rounded-lg hover:shadow-md transition">
                        <div class="flex justify-between items-start mb-3">
                            <div>
                                <h3 class="font-medium text-navy"><?php echo htmlspecialchars($exam['title']); ?> - <?php echo htmlspecialchars($exam['course_name']); ?></h3>
                                <p class="text-sm text-gray-600 mt-1"><?php echo htmlspecialchars($exam['description']); ?></p>
                            </div>
                            <span class="text-sm font-medium <?php echo $exam['completed_at'] ? 'text-red-600' : 'text-blue-600'; ?>">
                                <?php echo $exam['completed_at'] ? 'Completed' : 'Available'; ?>
                            </span>
                        </div>
                        <div class="flex justify-between items-center">
                            <div class="text-sm text-gray-600">
                                <?php if ($exam['completed_at']): ?>
                                <span class="font-medium">Score: <?php echo number_format($exam['score'], 1); ?>%</span>
                                <span class="text-xs text-gray-500 ml-2">Completed on <?php echo date('M j, Y', strtotime($exam['completed_at'])); ?></span>
                                <?php else: ?>
                                <span class="text-gray-500">Not attempted yet</span>
                                <?php endif; ?>
                            </div>
                            <a href="<?php echo $exam['completed_at'] ? 'review-exam.php?attempt_id=' . $exam['id'] : 'mock-exams.php?exam_id=' . $exam['id']; ?>" 
                               class="bg-gold text-navy px-4 py-2 rounded-lg hover:bg-blue-500 transition duration-200 text-sm font-medium">
                                <?php echo $exam['completed_at'] ? 'Review Exam' : 'Start Exam'; ?>
                            </a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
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
        
        // Animate progress bars
        document.querySelectorAll('.progress-bar').forEach(bar => {
            const width = bar.style.width;
            bar.style.width = '0';
            setTimeout(() => {
                bar.style.width = width;
            }, 500);
        });

        // Notification handling
        const notificationButton = document.getElementById('notificationButton');
        const notificationDropdown = document.getElementById('notificationDropdown');
        const notificationList = document.getElementById('notificationList');
        const notificationDot = document.getElementById('notificationDot');

        // Toggle dropdown
        notificationButton.addEventListener('click', () => {
            notificationDropdown.classList.toggle('hidden');
            // Mark notifications as read when dropdown is opened
            if (!notificationDropdown.classList.contains('hidden')) {
                markNotificationsAsRead();
            }
        });

        // Fetch notifications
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

                    // Update notification dot visibility
                    notificationDot.classList.toggle('hidden', unreadCount === 0);
                })
                .catch(error => {
                    console.error('Error fetching notifications:', error);
                });
        }

        // Map notification types to icons
        function getNotificationIcon(type) {
            const icons = {
                general: 'bell',
                assignment: 'file-alt',
                live_lesson: 'video',
                exam: 'clipboard-check'
            };
            return icons[type] || 'bell';
        }

        // Map notification types to colors
        function getNotificationColor(type) {
            const colors = {
                general: 'gray-600',
                assignment: 'blue-600',
                live_lesson: 'red-600',
                exam: 'green-600'
            };
            return colors[type] || 'gray-600';
        }

        // Mark notifications as read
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

        // Poll for notifications every 30 seconds
        fetchNotifications();
        setInterval(fetchNotifications, 30000);
    </script>
</body>
</html>