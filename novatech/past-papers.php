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
    $stmt = $pdo->prepare("SELECT first_name FROM students WHERE id = :user_id");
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
$package = $_SESSION['package_selected'] ?? 'Basic';
$features = $package_features[$package]['features'] ?? ['courses', 'past_papers'];

// Check if past_papers feature is available
if (!in_array('past_papers', $features)) {
    error_log("User $user_id attempted to access past papers without permission");
    header("Location: student-dashboard.php");
    exit;
}

// Fetch enrolled courses for sidebar and upload form
$courses = [];
try {
    $stmt = $pdo->prepare("SELECT course_id, course_name FROM enrollments WHERE user_id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching enrollments: " . $e->getMessage());
}

// Check if exam_papers has course_id column
$has_course_id = false;
try {
    $stmt = $pdo->prepare("SHOW COLUMNS FROM exam_papers LIKE 'course_id'");
    $stmt->execute();
    $has_course_id = $stmt->fetch() !== false;
} catch (PDOException $e) {
    error_log("Error checking exam_papers columns: " . $e->getMessage());
}

// Handle past paper upload
$upload_message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_paper'])) {
    $course_id = $_POST['course_id'] ?? null;
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $year = trim($_POST['year'] ?? '');
    $file = $_FILES['paper_file'] ?? null;

    // Validate inputs
    $errors = [];
    if (empty($title) || empty($description) || empty($year)) {
        $errors[] = "All fields are required.";
    }
    if (!is_numeric($year) || $year < 2000 || $year > date('Y')) {
        $errors[] = "Invalid year.";
    }
    if ($has_course_id && (empty($course_id) || !in_array($course_id, array_column($courses, 'course_id')))) {
        $errors[] = "You can only upload papers for enrolled courses (CAT, Mathematics, English, Physical Science).";
    }
    if ($file && $file['error'] === UPLOAD_ERR_OK) {
        $allowed_types = ['application/pdf'];
        $max_size = 10 * 1024 * 1024; // 10MB
        if (!in_array($file['type'], $allowed_types)) {
            $errors[] = "Only PDF files are allowed.";
        }
        if ($file['size'] > $max_size) {
            $errors[] = "File size exceeds 10MB limit.";
        }
    } else {
        $errors[] = "File upload failed.";
    }

    if (empty($errors)) {
        // Handle file upload
        $upload_dir = __DIR__ . '/uploads/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }
        $file_name = uniqid('nsc_paper_') . '_' . basename($file['name']);
        $file_path = $upload_dir . $file_name;
        $file_link = 'uploads/' . $file_name;

        if (move_uploaded_file($file['tmp_name'], $file_path)) {
            try {
                if ($has_course_id) {
                    $stmt = $pdo->prepare("
                        INSERT INTO exam_papers (course_id, title, description, file_link, year)
                        VALUES (:course_id, :title, :description, :file_link, :year)
                    ");
                    $stmt->execute([
                        'course_id' => $course_id,
                        'title' => $title,
                        'description' => $description,
                        'file_link' => $file_link,
                        'year' => $year
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO exam_papers (title, description, file_link, year)
                        VALUES (:title, :description, :file_link, :year)
                    ");
                    $stmt->execute([
                        'title' => $title,
                        'description' => $description,
                        'file_link' => $file_link,
                        'year' => $year
                    ]);
                }
                $upload_message = '<p class="text-green-600">NSC paper uploaded successfully!</p>';
            } catch (PDOException $e) {
                error_log("Error uploading NSC paper: " . $e->getMessage());
                $errors[] = "Failed to save paper to database.";
            }
        } else {
            $errors[] = "Failed to move uploaded file.";
        }
    }
    if (!empty($errors)) {
        $upload_message = '<p class="text-red-600">' . implode('<br>', $errors) . '</p>';
    }
}

// Fetch past papers
$past_papers = [];
try {
    if ($has_course_id) {
        $course_ids = array_column($courses, 'course_id');
        if (!empty($course_ids)) {
            $placeholders = implode(',', array_fill(0, count($course_ids), '?'));
            $stmt = $pdo->prepare("
                SELECT ep.title, ep.description, ep.file_link, ep.year, c.course_name
                FROM exam_papers ep
                JOIN courses c ON ep.course_id = c.id
                WHERE ep.course_id IN ($placeholders)
                ORDER BY ep.year DESC, c.course_name
            ");
            $stmt->execute($course_ids);
            $past_papers = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        $stmt = $pdo->prepare("
            SELECT ep.title, ep.description, ep.file_link, ep.year
            FROM exam_papers ep
            ORDER BY ep.year DESC
        ");
        $stmt->execute();
        $past_papers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    error_log("Error fetching NSC papers: " . $e->getMessage());
    $past_papers = [];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NSC Past Papers - NovaTech FET College</title>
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
                    <h1 class="text-xl font-bold text-navy">Past Papers</h1>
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

        <!-- Past Papers Content -->
        <main class="container mx-auto px-6 py-8">
            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-bold text-navy">Past Exam Papers</h2>
                    <div class="flex space-x-4">
                        <a href="search-papers.php" class="text-gold hover:underline">Search Papers</a>
                        <button id="toggleUploadForm" class="text-gold hover:underline">Upload NSC Paper</button>
                    </div>
                </div>

                <!-- Upload Form (Hidden by default) -->
                <div id="uploadForm" class="hidden mb-6 p-4 border border-gray-200 rounded-lg">
                    <h3 class="text-lg font-semibold text-navy mb-4">Upload NSC Past Paper</h3>
                    <?php if ($upload_message): ?>
                        <div class="mb-4"><?php echo $upload_message; ?></div>
                    <?php endif; ?>
                    <form method="POST" enctype="multipart/form-data" class="space-y-4">
                        <?php if ($has_course_id): ?>
                            <div>
                                <label for="course_id" class="block text-sm font-medium text-navy">Course</label>
                                <select name="course_id" id="course_id" class="w-full p-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-gold" required>
                                    <option value="">Select a course</option>
                                    <?php foreach ($courses as $course): ?>
                                        <?php if (in_array($course['course_name'], ['CAT', 'Mathematics', 'English', 'Physical Science'])): ?>
                                            <option value="<?php echo htmlspecialchars($course['course_id']); ?>">
                                                <?php echo htmlspecialchars($course['course_name']); ?>
                                            </option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                        <div>
                            <label for="title" class="block text-sm font-medium text-navy">Title</label>
                            <input type="text" name="title" id="title" class="w-full p-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-gold" required placeholder="e.g., NSC Mathematics Paper 1 2023">
                        </div>
                        <div>
                            <label for="description" class="block text-sm font-medium text-navy">Description</label>
                            <textarea name="description" id="description" class="w-full p-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-gold" required placeholder="e.g., Paper 1 for NSC Mathematics, covering algebra"></textarea>
                        </div>
                        <div>
                            <label for="year" class="block text-sm font-medium text-navy">Year</label>
                            <input type="number" name="year" id="year" class="w-full p-2 border rounded-lg focus:outline-none focus:ring-2 focus:ring-gold" required placeholder="e.g., 2023">
                        </div>
                        <div>
                            <label for="paper_file" class="block text-sm font-medium text-navy">Upload PDF</label>
                            <input type="file" name="paper_file" id="paper_file" accept=".pdf" class="w-full p-2 border rounded-lg" required>
                        </div>
                        <button type="submit" name="upload_paper" class="bg-navy text-white py-2 px-4 rounded-lg hover:bg-opacity-90 transition">Upload</button>
                    </form>
                </div>

                <!-- Past Papers List -->
                <?php if (empty($past_papers)): ?>
                    <p class="text-gray-600">No NSC past papers available. Upload a paper to get started!</p>
                <?php else: ?>
                    <div class="space-y-4">
                        <?php foreach ($past_papers as $index => $paper): ?>
                            <div class="flex justify-between items-center p-3 border border-gray-200 rounded-lg hover:shadow-md transition">
                                <div class="flex items-center">
                                    <div class="w-10 h-10 <?php echo $index % 2 == 0 ? 'bg-blue-100' : 'bg-purple-100'; ?> rounded-lg flex items-center justify-center mr-3">
                                        <i class="fas fa-file-alt <?php echo $index % 2 == 0 ? 'text-blue-600' : 'text-purple-600'; ?>"></i>
                                    </div>
                                    <div>
                                        <h3 class="font-medium text-navy"><?php echo htmlspecialchars($paper['title']); ?> - <?php echo htmlspecialchars($paper['year']); ?></h3>
                                        <p class="text-sm text-gray-600">
                                            <?php echo $has_course_id ? htmlspecialchars($paper['course_name']) . ' - ' : ''; ?>
                                            <?php echo htmlspecialchars($paper['description']); ?>
                                        </p>
                                    </div>
                                </div>
                                <?php if ($paper['file_link'] && (filter_var($paper['file_link'], FILTER_VALIDATE_URL) || file_exists(__DIR__ . '/' . $paper['file_link']))): ?>
                                    <a href="<?php echo htmlspecialchars($paper['file_link']); ?>" class="bg-navy text-white text-sm py-1 px-3 rounded-lg hover:bg-opacity-90 transition" target="_blank">Download</a>
                                <?php else: ?>
                                    <span class="text-gray-500 text-sm">File unavailable</span>
                                <?php endif; ?>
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
        
        if (menuButton) {
            menuButton.addEventListener('click', () => {
                sidebar.classList.add('active');
                overlay.classList.add('active');
            });
        }
        
        if (closeSidebar) {
            closeSidebar.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
        }
        
        overlay.addEventListener('click', () => {
            sidebar.classList.remove('active');
            overlay.classList.remove('active');
        });

        // Toggle upload form
        const toggleUploadForm = document.getElementById('toggleUploadForm');
        const uploadForm = document.getElementById('uploadForm');
        toggleUploadForm.addEventListener('click', () => {
            uploadForm.classList.toggle('hidden');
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
                live_lesson: 'green-600',
                exam: 'purple-600'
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