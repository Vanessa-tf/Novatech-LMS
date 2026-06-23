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

// Fetch subjects taught by the teacher
$subjects = [];
try {
    $stmt = $pdo->prepare("
        SELECT DISTINCT c.id, c.course_name, 
               COUNT(DISTINCT sta.student_id) as student_count,
               (SELECT COUNT(*) FROM course_content WHERE course_id = c.id) as content_count
        FROM courses c
        JOIN student_teacher_assignments sta ON c.id = sta.course_id
        WHERE sta.teacher_id = ?
        GROUP BY c.id, c.course_name
        ORDER BY c.course_name
    ");
    $stmt->execute([$teacher_id]);
    $subjects = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching subjects for teacher $teacher_id: " . $e->getMessage());
}

// Fetch additional teacher subjects from teacher_subjects table if available
try {
    $stmt = $pdo->prepare("
        SELECT DISTINCT c.id, c.course_name, 
               0 as student_count,
               (SELECT COUNT(*) FROM course_content WHERE course_id = c.id) as content_count
        FROM courses c
        JOIN teacher_subjects ts ON c.id = ts.course_id
        WHERE ts.teacher_id = ?
        AND c.id NOT IN (SELECT course_id FROM student_teacher_assignments WHERE teacher_id = ?)
    ");
    $stmt->execute([$teacher_id, $teacher_id]);
    $additional_subjects = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Merge both subject lists
    $subjects = array_merge($subjects, $additional_subjects);
} catch (PDOException $e) {
    error_log("Error fetching additional subjects for teacher $teacher_id: " . $e->getMessage());
}

// If no subjects found, try to get from tutor_subjects in users table
if (empty($subjects)) {
    try {
        $stmt = $pdo->prepare("SELECT tutor_subjects FROM users WHERE id = ? AND role = 'teacher'");
        $stmt->execute([$teacher_id]);
        $teacher_data = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($teacher_data && $teacher_data['tutor_subjects']) {
            $tutor_subjects = json_decode($teacher_data['tutor_subjects'], true);
            if (is_array($tutor_subjects)) {
                foreach ($tutor_subjects as $subject_name) {
                    $stmt = $pdo->prepare("SELECT id, course_name FROM courses WHERE course_name LIKE ?");
                    $stmt->execute(["%$subject_name%"]);
                    $course = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($course) {
                        $subjects[] = [
                            'id' => $course['id'],
                            'course_name' => $course['course_name'],
                            'student_count' => 0,
                            'content_count' => 0
                        ];
                    }
                }
            }
        }
    } catch (PDOException $e) {
        error_log("Error fetching tutor subjects: " . $e->getMessage());
    }
}

// Define subject descriptions and icons
$subject_config = [
    'Mathematics' => [
        'description' => 'Master algebra, calculus, geometry, and problem-solving techniques',
        'icon' => 'fa-calculator',
        'color' => 'blue',
        'chapters' => [
            'Algebra and Equations',
            'Functions and Graphs',
            'Trigonometry',
            'Calculus',
            'Statistics and Probability',
            'Euclidean Geometry',
            'Analytical Geometry',
            'Financial Mathematics'
        ]
    ],
    'Physical Science' => [
        'description' => 'Physics and chemistry concepts for matric success',
        'icon' => 'fa-atom',
        'color' => 'purple',
        'chapters' => [
            'Mechanics',
            'Waves, Sound and Light',
            'Electricity and Magnetism',
            'Matter and Materials',
            'Chemical Change',
            'Chemical Systems',
            'Reactions and Rates',
            'Organic Chemistry'
        ]
    ],
    'CAT' => [
        'description' => 'Computer Applications Technology and digital literacy',
        'icon' => 'fa-laptop-code',
        'color' => 'green',
        'chapters' => [
            'Introduction to Computers',
            'Hardware and Software',
            'Networks and Security',
            'Spreadsheets and Databases',
            'Programming Basics',
            'Web Development',
            'Systems Analysis',
            'IT Project Management'
        ]
    ],
    'English' => [
        'description' => 'Language skills, literature analysis, and communication',
        'icon' => 'fa-book-open',
        'color' => 'yellow',
        'chapters' => [
            'Grammar Fundamentals',
            'Essay Writing',
            'Poetry Analysis',
            'Prose Analysis',
            'Comprehension Skills',
            'Creative Writing',
            'Oral Communication',
            'Literary Devices'
        ]
    ]
];

// Helper function to get subject configuration
function getSubjectConfig($subject_name, $subject_config) {
    foreach ($subject_config as $key => $config) {
        if (stripos($subject_name, $key) !== false) {
            return $config;
        }
    }
    // Default configuration for unknown subjects
    return [
        'description' => 'Comprehensive course covering essential concepts and skills',
        'icon' => 'fa-book',
        'color' => 'gray',
        'chapters' => [
            'Course Introduction',
            'Fundamental Concepts',
            'Advanced Topics',
            'Practical Applications',
            'Review and Assessment'
        ]
    ];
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
        .notification-dot { 
            position: absolute; 
            top: -5px; 
            right: -5px; 
            width: 12px; 
            height: 12px; 
            background-color: #ef4444; 
            border-radius: 50%; 
        }
        .chapter-list { max-height: 0; overflow: hidden; transition: max-height 0.3s ease-out; }
        .chapter-list.active { max-height: 500px; }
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
        <header class="bg-white shadow-md">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars text-xl"></i></button>
                    <h1 class="text-xl font-bold text-navy">My Subjects</h1>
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

        <!-- My Subjects Content -->
        <main class="container mx-auto px-6 py-8">
            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                <!-- Header section -->
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-bold text-navy">My Teaching Subjects</h2>
                </div>

                <?php if (empty($subjects)): ?>
                    <div class="text-center py-12">
                        <div class="w-24 h-24 bg-gray-100 rounded-full flex items-center justify-center mx-auto mb-4">
                            <i class="fas fa-book-open text-gray-400 text-3xl"></i>
                        </div>
                        <h3 class="text-xl font-semibold text-gray-600 mb-2">No Subjects Assigned</h3>
                        <p class="text-gray-500 mb-6">You haven't been assigned to teach any subjects yet.</p>
                        <a href="teacher-settings.php" class="bg-gold text-navy font-bold py-2 px-6 rounded-lg hover:bg-yellow-500 transition">
                            Update Teaching Subjects
                        </a>
                    </div>
                <?php else: ?>
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                        <?php foreach ($subjects as $index => $subject): 
                            $config = getSubjectConfig($subject['course_name'], $subject_config);
                            $color_classes = [
                                'blue' => ['bg' => 'bg-blue-100', 'text' => 'text-blue-600'],
                                'purple' => ['bg' => 'bg-purple-100', 'text' => 'text-purple-600'],
                                'green' => ['bg' => 'bg-green-100', 'text' => 'text-green-600'],
                                'yellow' => ['bg' => 'bg-yellow-100', 'text' => 'text-yellow-600'],
                                'gray' => ['bg' => 'bg-gray-100', 'text' => 'text-gray-600']
                            ];
                            $color_class = $color_classes[$config['color']] ?? $color_classes['gray'];
                        ?>
                            <div class="border border-gray-200 rounded-lg p-4 hover:shadow-md transition">
                                <div class="flex items-center justify-between mb-3">
                                    <div class="flex items-center">
                                        <div class="w-10 h-10 <?php echo $color_class['bg']; ?> rounded-lg flex items-center justify-center mr-3">
                                            <i class="fas <?php echo $config['icon']; ?> <?php echo $color_class['text']; ?>"></i>
                                        </div>
                                        <h3 class="font-semibold text-navy"><?php echo htmlspecialchars($subject['course_name']); ?></h3>
                                    </div>
                                    <button class="text-gold toggle-chapters" data-target="chapters-<?php echo $index; ?>">
                                        <i class="fas fa-chevron-down"></i>
                                    </button>
                                </div>
                                <p class="text-gray-600 text-sm mb-3"><?php echo $config['description']; ?></p>
                                
                                <!-- Chapters List -->
                                <div id="chapters-<?php echo $index; ?>" class="chapter-list">
                                    <h4 class="text-sm font-medium text-navy mb-2">Course Chapters:</h4>
                                    <ul class="text-sm text-gray-600 space-y-1 mb-3">
                                        <?php foreach ($config['chapters'] as $chapter): ?>
                                        <li class="flex items-center">
                                            <i class="fas fa-bookmark text-gold mr-2 text-xs"></i>
                                            <?php echo $chapter; ?>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                                
                                <div class="flex justify-between items-center text-sm text-gray-600 mb-3">
                                    <div class="flex items-center">
                                        <i class="fas fa-users mr-1"></i>
                                        <span><?php echo $subject['student_count']; ?> students</span>
                                    </div>
                                    <div class="flex items-center">
                                        <i class="fas fa-file-alt mr-1"></i>
                                        <span><?php echo $subject['content_count']; ?> resources</span>
                                    </div>
                                </div>
                                
                                <div class="flex justify-between items-center">
                                    <a href="my-students.php?subject=<?php echo urlencode($subject['course_name']); ?>" class="text-blue-600 text-sm font-medium hover:underline">
                                        View Students
                                    </a>
                                    <a href="teacher-course-content.php?course_id=<?php echo $subject['id']; ?>" class="text-gold text-sm font-medium">
                                        Manage Content
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <script>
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
?>