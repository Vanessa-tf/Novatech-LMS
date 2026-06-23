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

// Fetch students assigned to this teacher
$students = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            s.id,
            s.first_name,
            s.surname,
            s.email,
            s.package_selected,
            s.subscription_status,
            s.financier_name,
            f.id as financier_id,
            f.email as financier_email,
            GROUP_CONCAT(DISTINCT c.course_name ORDER BY c.course_name SEPARATOR ', ') as subjects,
            COUNT(DISTINCT c.id) as subject_count,
            AVG(e.progress) as avg_progress,
            MAX(dm.created_at) as last_message_date
        FROM students s
        JOIN student_teacher_assignments sta ON s.id = sta.student_id
        JOIN courses c ON sta.course_id = c.id
        LEFT JOIN enrollments e ON s.id = e.user_id AND c.id = e.course_id
        LEFT JOIN direct_messages dm ON (dm.sender_id = s.id AND dm.receiver_id = ?) OR (dm.receiver_id = s.id AND dm.sender_id = ?)
        LEFT JOIN financiers f ON s.id = f.student_id
        WHERE sta.teacher_id = ?
        GROUP BY s.id, s.first_name, s.surname, s.email, s.package_selected, s.subscription_status, s.financier_name, f.id, f.email
        ORDER BY s.first_name, s.surname
    ");
    $stmt->execute([$teacher_id, $teacher_id, $teacher_id]);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching students for teacher $teacher_id: " . $e->getMessage());
}

// Get filter parameters
$filter_subject = $_GET['subject'] ?? '';
$filter_package = $_GET['package'] ?? '';
$search_term = $_GET['search'] ?? '';

// Apply filters if set
if ($filter_subject || $filter_package || $search_term) {
    $filtered_students = [];
    foreach ($students as $student) {
        $matches = true;
        
        // Filter by subject
        if ($filter_subject && stripos($student['subjects'], $filter_subject) === false) {
            $matches = false;
        }
        
        // Filter by package
        if ($filter_package && $student['package_selected'] !== $filter_package) {
            $matches = false;
        }
        
        // Filter by search term
        if ($search_term) {
            $search_lower = strtolower($search_term);
            $name_match = stripos($student['first_name'] . ' ' . $student['surname'], $search_term) !== false;
            $email_match = stripos($student['email'], $search_term) !== false;
            if (!$name_match && !$email_match) {
                $matches = false;
            }
        }
        
        if ($matches) {
            $filtered_students[] = $student;
        }
    }
    $students = $filtered_students;
}

// Get unique subjects and packages for filters
$all_subjects = [];
$all_packages = [];
foreach ($students as $student) {
    if ($student['subjects']) {
        $student_subjects = explode(', ', $student['subjects']);
        foreach ($student_subjects as $subject) {
            if (!in_array($subject, $all_subjects)) {
                $all_subjects[] = $subject;
            }
        }
    }
    if ($student['package_selected'] && !in_array($student['package_selected'], $all_packages)) {
        $all_packages[] = $student['package_selected'];
    }
}
sort($all_subjects);
sort($all_packages);

// Calculate statistics
$total_students = count($students);
$premium_students = count(array_filter($students, function($s) { return $s['package_selected'] === 'Premium'; }));
$standard_students = count(array_filter($students, function($s) { return $s['package_selected'] === 'Standard'; }));
$basic_students = count(array_filter($students, function($s) { return $s['package_selected'] === 'Basic'; }));
$avg_progress_all = $total_students > 0 ? round(array_sum(array_column($students, 'avg_progress')) / $total_students, 1) : 0;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Students - NovaTech FET College</title>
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
        .progress-bar { transition: width 1s ease-in-out; }
        .student-card:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1); }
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
                    <h1 class="text-xl font-bold text-navy">My Students</h1>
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

        <!-- My Students Content -->
        <main class="container mx-auto px-6 py-8">
            <!-- Statistics Overview -->
            <div class="grid grid-cols-1 md:grid-cols-4 lg:grid-cols-3 gap-14 mb-7">
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center mr-3">
                            <i class="fas fa-users text-blue-600 text-xl"></i>
                        </div>
                        <div>
                            <h3 class="text-2xl font-bold text-navy"><?php echo $total_students; ?></h3>
                            <p class="text-gray-600">Total Students</p>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mr-3">
                            <i class="fas fa-chart-line text-green-600 text-xl"></i>
                        </div>
                        <div>
                            <h3 class="text-2xl font-bold text-navy"><?php echo $avg_progress_all; ?>%</h3>
                            <p class="text-gray-600">Avg Progress</p>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center mr-3">
                            <i class="fas fa-graduation-cap text-yellow-600 text-xl"></i>
                        </div>
                        <div>
                            <h3 class="text-2xl font-bold text-navy"><?php echo count($all_subjects); ?></h3>
                            <p class="text-gray-600">Subjects Taught</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Filters and Search -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8 dashboard-card">
                <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                    <h2 class="text-xl font-bold text-navy">Student Directory</h2>
                    
                    <form method="GET" class="flex flex-col sm:flex-row gap-4 flex-1 lg:flex-initial lg:justify-end">
                        <!-- Search -->
                        <div class="relative">
                            <input type="text" name="search" placeholder="Search students..." 
                                   value="<?php echo htmlspecialchars($search_term); ?>"
                                   class="pl-10 pr-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                            <i class="fas fa-search absolute left-3 top-3 text-gray-400"></i>
                        </div>
                        
                        <!-- Subject Filter -->
                        <select name="subject" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                            <option value="">All Subjects</option>
                            <?php foreach ($all_subjects as $subject): ?>
                                <option value="<?php echo htmlspecialchars($subject); ?>" 
                                    <?php echo $filter_subject === $subject ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($subject); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        
                        <!-- Package Filter -->
                        <select name="package" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                            <option value="">All Packages</option>
                            <?php foreach ($all_packages as $package): ?>
                                <option value="<?php echo htmlspecialchars($package); ?>" 
                                    <?php echo $filter_package === $package ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($package); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        
                        <button type="submit" class="bg-gold text-navy font-bold py-2 px-6 rounded-lg hover:bg-yellow-500 transition">
                            Filter
                        </button>
                        
                        <?php if ($filter_subject || $filter_package || $search_term): ?>
                            <a href="my-students.php" class="bg-gray-500 text-white font-bold py-2 px-6 rounded-lg hover:bg-gray-600 transition flex items-center">
                                <i class="fas fa-times mr-2"></i> Clear
                            </a>
                        <?php endif; ?>
                    </form>
                </div>
            </div>

            <!-- Students List -->
            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                <?php if (empty($students)): ?>
                    <div class="text-center py-12">
                        <div class="w-24 h-24 bg-gray-100 rounded-full flex items-center justify-center mx-auto mb-4">
                            <i class="fas fa-user-graduate text-gray-400 text-3xl"></i>
                        </div>
                        <h3 class="text-xl font-semibold text-gray-600 mb-2">
                            <?php echo ($filter_subject || $filter_package || $search_term) ? 'No Students Match Your Filters' : 'No Students Assigned'; ?>
                        </h3>
                        <p class="text-gray-500">
                            <?php if ($filter_subject || $filter_package || $search_term): ?>
                                Try adjusting your filters or search terms.
                            <?php else: ?>
                                You haven't been assigned any students yet.
                            <?php endif; ?>
                        </p>
                    </div>
                <?php else: ?>
                    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-6">
                        <?php foreach ($students as $student): 
                            $student_initials = strtoupper(substr($student['first_name'], 0, 1) . substr($student['surname'], 0, 1));
                            $progress = $student['avg_progress'] ? round($student['avg_progress'], 1) : 0;
                            $package_color = [
                                'Premium' => 'bg-purple-100 text-purple-800',
                                'Standard' => 'bg-blue-100 text-blue-800',
                                'Basic' => 'bg-gray-100 text-gray-800'
                            ][$student['package_selected']] ?? 'bg-gray-100 text-gray-800';
                        ?>
                            <div class="border border-gray-200 rounded-lg p-6 student-card transition-all duration-200 relative">
                                <!-- Package Status Badge - Positioned at top right corner, overlapping the card -->
                                <div class="absolute -top-2 -right-2">
                                    <span class="text-xs font-bold px-3 py-1 rounded-full shadow-md <?php echo $package_color; ?>">
                                        <?php echo htmlspecialchars($student['package_selected']); ?>
                                    </span>
                                </div>
                                
                                <div class="flex items-center mb-4">
                                    <div class="w-12 h-12 bg-gradient-to-r from-blue-500 to-purple-600 rounded-full flex items-center justify-center mr-3">
                                        <span class="text-white font-bold text-sm"><?php echo $student_initials; ?></span>
                                    </div>
                                    <div>
                                        <h3 class="font-semibold text-navy"><?php echo htmlspecialchars($student['first_name'] . ' ' . $student['surname']); ?></h3>
                                        <p class="text-sm text-gray-600"><?php echo htmlspecialchars($student['email']); ?></p>
                                    </div>
                                </div>
                                
                                <div class="mb-4">
                                    <div class="flex justify-between text-sm text-gray-600 mb-2">
                                        <span>Progress</span>
                                        <span><?php echo $progress; ?>%</span>
                                    </div>
                                    <div class="w-full bg-gray-200 rounded-full h-2">
                                        <div class="bg-gold h-2 rounded-full progress-bar" style="width: <?php echo $progress; ?>%"></div>
                                    </div>
                                </div>
                                
                                <div class="mb-4">
                                    <p class="text-sm text-gray-600 mb-2">
                                        <i class="fas fa-book mr-2"></i>
                                        <strong><?php echo $student['subject_count']; ?> subject(s):</strong> 
                                        <?php echo htmlspecialchars($student['subjects']); ?>
                                    </p>
                                    <!-- Display Parent Name if it exists -->
                                    <?php if ($student['financier_name']): ?>
                                        <p class="text-sm text-gray-600">
                                            <i class="fas fa-user-tie mr-2"></i>
                                            <?php echo htmlspecialchars($student['financier_name']); ?>
                                        </p>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="flex justify-between items-center">
                                    <span class="text-xs text-gray-500">
                                        <?php if ($student['last_message_date']): ?>
                                            Last contact: <?php echo time_elapsed_string($student['last_message_date']); ?>
                                        <?php endif; ?>
                                    </span>
                                    <div class="flex space-x-2">
                                        <!-- Link to send message to the student -->
                                        <a href="teacher-messages.php?to=<?php echo $student['id']; ?>&type=student" 
                                           class="text-blue-600 hover:text-blue-800 transition" title="Send Message to Student">
                                            <i class="fas fa-envelope"></i>
                                        </a>
                                        <!-- Link to send message to the parent, ONLY if parent exists -->
                                        <?php if ($student['financier_name'] && $student['financier_id']): ?>
                                            <a href="teacher-messages.php?to=<?php echo $student['financier_id']; ?>&type=parent&parent_name=<?php echo urlencode($student['financier_name']); ?>&student_name=<?php echo urlencode($student['first_name'] . ' ' . $student['surname']); ?>" 
                                               class="text-green-600 hover:text-green-800 transition" title="Send Message to Parent">
                                                <i class="fas fa-user-tie"></i>
                                            </a>
                                        <?php endif; ?>
                                        <a href="view-student-progress.php?student_id=<?php echo $student['id']; ?>" 
                                           class="text-green-600 hover:text-green-800 transition" title="View Progress">
                                            <i class="fas fa-chart-line"></i>
                                        </a>
                                    </div>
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