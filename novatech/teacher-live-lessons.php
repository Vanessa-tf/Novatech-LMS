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

// Fetch subjects taught by this teacher from student_teacher_assignments
$subjects = [];
$subject_query = "
    SELECT DISTINCT c.id, c.course_name
    FROM courses c 
    JOIN student_teacher_assignments sta ON c.id = sta.course_id
    WHERE sta.teacher_id = $teacher_id
    ORDER BY c.course_name
";
$subject_result = $conn->query($subject_query);
if ($subject_result) {
    while ($row = $subject_result->fetch_assoc()) {
        $subjects[] = $row;
    }
}

// Fetch students for each subject
$subject_students = [];
foreach ($subjects as $subject) {
    $student_query = "
        SELECT s.id, s.first_name, s.surname, s.email
        FROM students s
        JOIN student_teacher_assignments sta ON s.id = sta.student_id
        WHERE sta.teacher_id = $teacher_id AND sta.course_id = {$subject['id']}
        ORDER BY s.first_name, s.surname
    ";
    $student_result = $conn->query($student_query);
    $students = [];
    if ($student_result) {
        while ($student = $student_result->fetch_assoc()) {
            $students[] = $student;
        }
    }
    $subject_students[$subject['id']] = $students;
}

// Fetch upcoming live lessons for these subjects (next 7 days)
$upcoming_lessons = [];
$lesson_query = "
    SELECT ll.id, ll.lesson_name, ll.date, ll.start_time, ll.end_time, 
           ll.link, c.course_name
    FROM live_lessons ll
    JOIN courses c ON ll.course_id = c.id
    WHERE ll.course_id IN (
        SELECT DISTINCT course_id FROM student_teacher_assignments WHERE teacher_id = $teacher_id
    )
    AND (ll.date > CURDATE() OR (ll.date = CURDATE() AND ll.end_time > CURTIME()))
    AND ll.date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
    ORDER BY ll.date ASC, ll.start_time ASC
    LIMIT 5
";
$lesson_result = $conn->query($lesson_query);
if ($lesson_result) {
    while ($row = $lesson_result->fetch_assoc()) {
        $upcoming_lessons[] = $row;
    }
}

// Generate default Teams links based on subject names
foreach ($subjects as &$subject) {
    $subject_code = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', substr($subject['course_name'], 0, 6)));
    $subject['teams_link'] = "https://teams.microsoft.com/l/team/19%3a" . $subject_code . "_" . $teacher_id . "%40thread.tacv2/conversations?groupId=" . $subject_code . "&tenantId=novatech";
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Live Lessons - NovaTech FET College</title>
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
        .subject-card { transition: all 0.3s ease; }
        .subject-card:hover { transform: scale(1.02); }
        .student-modal { 
            display: none; 
            position: fixed; 
            top: 0; 
            left: 0; 
            width: 100%; 
            height: 100%; 
            background-color: rgba(0,0,0,0.5); 
            z-index: 1000; 
        }
        .student-modal-content { 
            background-color: white; 
            margin: 5% auto; 
            padding: 20px; 
            border-radius: 10px; 
            width: 80%; 
            max-width: 600px; 
            max-height: 80vh;
            overflow-y: auto;
        }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
            .student-modal-content { width: 95%; margin: 10% auto; }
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

    <!-- Student Modal -->
    <div id="studentModal" class="student-modal">
        <div class="student-modal-content">
            <div class="flex justify-between items-center mb-4">
                <h3 class="text-xl font-bold text-navy" id="modalTitle">Students</h3>
                <button class="text-gray-500 hover:text-gray-700" onclick="closeStudentModal()">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div id="studentList" class="space-y-3">
                <!-- Students will be loaded here -->
            </div>
            <div class="mt-6 text-center">
                <button onclick="closeStudentModal()" class="bg-navy text-white py-2 px-6 rounded-lg hover:bg-opacity-90 transition">Close</button>
            </div>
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
                    <h1 class="text-xl font-bold text-navy">Teacher Live Lessons</h1>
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

        <!-- Teacher Live Lessons Content -->
        <main class="container mx-auto px-6 py-8 pt-20 md:pt-24">
            <!-- Upcoming Lessons Section -->
            <?php if (!empty($upcoming_lessons)): ?>
            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card mb-8">
                <h2 class="text-xl font-bold text-navy mb-4">Upcoming Live Lessons</h2>
                <div class="space-y-4">
                    <?php foreach ($upcoming_lessons as $lesson): ?>
                    <div class="flex justify-between items-center p-4 border border-gray-200 rounded-lg hover:shadow-md transition">
                        <div class="flex items-center">
                            <div class="w-10 h-10 bg-blue-100 rounded-lg flex items-center justify-center mr-3">
                                <i class="fas fa-video text-blue-600"></i>
                            </div>
                            <div>
                                <h3 class="font-medium text-navy"><?php echo htmlspecialchars($lesson['lesson_name']); ?></h3>
                                <p class="text-sm text-gray-600">
                                    <i class="far fa-clock mr-2"></i><?php echo date('D, M d', strtotime($lesson['date'])); ?>, <?php echo date('g:i A', strtotime($lesson['start_time'])); ?> - <?php echo date('g:i A', strtotime($lesson['end_time'])); ?>
                                </p>
                                <p class="text-sm text-gray-600">
                                    <i class="fas fa-book mr-2"></i><?php echo htmlspecialchars($lesson['course_name']); ?>
                                </p>
                            </div>
                        </div>
                        <div>
                            <?php if (!empty($lesson['link'])): ?>
                                <a href="<?php echo htmlspecialchars($lesson['link']); ?>" class="bg-navy text-white text-sm py-2 px-4 rounded-lg hover:bg-opacity-90 transition" target="_blank">
                                    <i class="fas fa-external-link-alt mr-1"></i> Join Lesson
                                </a>
                            <?php else: ?>
                                <span class="text-gray-500 text-sm">Link not available</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Subjects Section -->
            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-bold text-navy">My Teaching Subjects</h2>
                </div>
                
                <?php if (empty($subjects)): ?>
                    <p class="text-gray-600">You are not assigned to any subjects yet.</p>
                <?php else: ?>
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                        <?php foreach ($subjects as $subject): ?>
                            <?php 
                            $student_count = isset($subject_students[$subject['id']]) ? count($subject_students[$subject['id']]) : 0;
                            ?>
                            <div class="subject-card bg-gradient-to-br from-blue-50 to-indigo-50 border border-blue-100 rounded-xl p-6 shadow-sm">
                                <div class="flex items-center mb-4">
                                    <div class="w-12 h-12 bg-navy rounded-lg flex items-center justify-center mr-3">
                                        <i class="fas fa-book text-white"></i>
                                    </div>
                                    <div>
                                        <h3 class="text-lg font-bold text-navy"><?php echo htmlspecialchars($subject['course_name']); ?></h3>
                                        <p class="text-sm text-gray-600"><?php echo $student_count; ?> student(s)</p>
                                    </div>
                                </div>
                                
                                <div class="mb-4">
                                    <p class="text-sm text-gray-600 mb-2">Teams Link for this subject:</p>
                                    <?php if (!empty($subject['teams_link'])): ?>
                                        <a href="<?php echo htmlspecialchars($subject['teams_link']); ?>" 
                                           class="inline-flex items-center bg-blue-600 text-white text-sm py-2 px-4 rounded-lg hover:bg-blue-700 transition" 
                                           target="_blank">
                                            <i class="fab fa-microsoft mr-2"></i> Join Teams
                                        </a>
                                    <?php else: ?>
                                        <p class="text-sm text-gray-500">No Teams link configured</p>
                                        <a href="teacher-settings.php" class="text-sm text-gold hover:underline">Configure in settings</a>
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

        // Student modal functionality
        const studentModal = document.getElementById('studentModal');
        
        function showStudents(subjectId, subjectName) {
            const modalTitle = document.getElementById('modalTitle');
            const studentList = document.getElementById('studentList');
            
            modalTitle.textContent = `Students - ${subjectName}`;
            
            // Get students data from PHP (we'll use the data we already have)
            const students = <?php echo json_encode($subject_students); ?>;
            
            if (students[subjectId] && students[subjectId].length > 0) {
                let html = '';
                students[subjectId].forEach(student => {
                    html += `
                        <div class="flex items-center p-3 border border-gray-200 rounded-lg">
                            <div class="w-10 h-10 bg-blue-100 rounded-full flex items-center justify-center mr-3">
                                <span class="text-blue-800 font-semibold text-sm">
                                    ${student.first_name.charAt(0)}${student.surname.charAt(0)}
                                </span>
                            </div>
                            <div class="flex-1">
                                <div class="font-medium text-gray-900">${student.first_name} ${student.surname}</div>
                                <div class="text-sm text-gray-500">${student.email}</div>
                            </div>
                        </div>
                    `;
                });
                studentList.innerHTML = html;
            } else {
                studentList.innerHTML = '<p class="text-gray-600 text-center py-4">No students assigned to this subject.</p>';
            }
            
            studentModal.style.display = 'block';
        }
        
        function closeStudentModal() {
            studentModal.style.display = 'none';
        }
        
        // Close modal when clicking outside
        window.addEventListener('click', (event) => {
            if (event.target === studentModal) {
                closeStudentModal();
            }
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
            if (!notificationButton.contains(event.target) && !notificationDropdown.contains(event.target)) {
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