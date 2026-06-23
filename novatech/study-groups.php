<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Set timezone to UTC to match database
date_default_timezone_set('UTC');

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

// Check if social_forums feature is available
if (!in_array('social_forums', $features)) {
    error_log("User $user_id attempted to access study groups without permission");
    header("Location: student-dashboard.php");
    exit;
}

// Fetch enrolled courses for filtering
$courses = [];
try {
    $stmt = $pdo->prepare("SELECT e.course_id, c.course_name FROM enrollments e JOIN courses c ON e.course_id = c.id WHERE e.user_id = :user_id LIMIT :max_subjects");
    $stmt->bindValue('user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindValue('max_subjects', $max_subjects, PDO::PARAM_INT);
    $stmt->execute();
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($courses)) {
        error_log("No enrollments found for user $user_id");
    }
} catch (PDOException $e) {
    error_log("Error fetching enrollments for user $user_id: " . $e->getMessage());
}

// Handle group creation
$errors = [];
$success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_group'])) {
    $course_id = $_POST['course_id'] ?? '';
    $group_name = trim($_POST['group_name'] ?? '');
    $description = trim($_POST['description'] ?? '');

    // Validate inputs
    if (empty($course_id) || !in_array($course_id, array_column($courses, 'course_id'))) {
        $errors[] = "Please select a valid enrolled course.";
    }
    if (empty($group_name)) {
        $errors[] = "Group name is required.";
    }
    if (strlen($group_name) > 255) {
        $errors[] = "Group name must be 255 characters or less.";
    }
    if (strlen($description) > 1000) {
        $errors[] = "Description must be 1000 characters or less.";
    }

    // Insert group if no errors
    if (empty($errors)) {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("
                INSERT INTO study_groups (course_id, name, description, members_count, last_active)
                VALUES (:course_id, :name, :description, 1, NOW())
            ");
            $stmt->execute([
                'course_id' => $course_id,
                'name' => $group_name,
                'description' => $description
            ]);

            // Add user to group
            $group_id = $pdo->lastInsertId();
            $stmt = $pdo->prepare("INSERT INTO group_members (study_group_id, user_id, joined_at) VALUES (:group_id, :user_id, NOW())");
            $stmt->execute(['group_id' => $group_id, 'user_id' => $user_id]);

            // Add notification
            $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, created_at) VALUES (:user_id, 'study_group', :message, NOW())");
            $stmt->execute([
                'user_id' => $user_id,
                'message' => "You created the study group '$group_name'."
            ]);

            $pdo->commit();
            $success = "Study group created successfully!";
            header("Location: study-groups.php?group_id=$group_id");
            exit;
        } catch (PDOException $e) {
            $pdo->rollBack();
            error_log("Error creating study group for user $user_id: " . $e->getMessage());
            $errors[] = "An error occurred while creating the group. Please try again.";
        }
    }
}

// Handle joining a group
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['join_group'])) {
    $group_id = $_POST['group_id'] ?? 0;
    try {
        // Check if user is already a member
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM group_members WHERE study_group_id = :group_id AND user_id = :user_id");
        $stmt->execute(['group_id' => $group_id, 'user_id' => $user_id]);
        if ($stmt->fetchColumn() == 0) {
            $stmt = $pdo->prepare("INSERT INTO group_members (study_group_id, user_id, joined_at) VALUES (:group_id, :user_id, NOW())");
            $stmt->execute(['group_id' => $group_id, 'user_id' => $user_id]);

            $stmt = $pdo->prepare("UPDATE study_groups SET members_count = members_count + 1, last_active = NOW() WHERE id = :group_id");
            $stmt->execute(['group_id' => $group_id]);

            // Add notification
            $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, message, created_at) VALUES (:user_id, 'study_group', :message, NOW())");
            $stmt->execute([
                'user_id' => $user_id,
                'message' => "You joined a study group."
            ]);

            $success = "Joined group successfully!";
            header("Location: study-groups.php?group_id=$group_id");
            exit;
        } else {
            $errors[] = "You are already a member of this group.";
        }
    } catch (PDOException $e) {
        error_log("Error joining group $group_id for user $user_id: " . $e->getMessage());
        $errors[] = "An error occurred while joining the group. Please try again.";
    }
}

// Fetch study groups for enrolled courses
$study_groups = [];
try {
    $course_ids = array_column($courses, 'course_id');
    if (!empty($course_ids)) {
        $placeholders = implode(',', array_fill(0, count($course_ids), '?'));
        $query = "
            SELECT sg.id, sg.course_id, sg.name, sg.description, sg.members_count, sg.last_active, c.course_name,
                   (SELECT COUNT(*) FROM group_members gm WHERE gm.study_group_id = sg.id AND gm.user_id = ?) AS is_member
            FROM study_groups sg
            JOIN courses c ON sg.course_id = c.id
            WHERE sg.course_id IN ($placeholders)
            ORDER BY sg.last_active DESC
        ";
        $stmt = $pdo->prepare($query);
        // Bind user_id as first parameter, then course_ids
        $stmt->bindValue(1, $user_id, PDO::PARAM_INT);
        // Bind each course_id individually
        foreach ($course_ids as $index => $course_id) {
            $stmt->bindValue($index + 2, $course_id, PDO::PARAM_INT);
        }
        $stmt->execute();
        $study_groups = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($study_groups)) {
            error_log("No study groups found for user $user_id with course_ids: " . implode(',', $course_ids));
        }
    } else {
        error_log("No course IDs available for user $user_id");
    }
} catch (PDOException $e) {
    error_log("Error fetching study groups for user $user_id: " . $e->getMessage());
    $study_groups = [];
}

// Fetch messages for selected group (if any)
$messages = [];
$selected_group_id = isset($_GET['group_id']) ? (int)$_GET['group_id'] : 0;
if ($selected_group_id && in_array($selected_group_id, array_column($study_groups, 'id'))) {
    try {
        $stmt = $pdo->prepare("
            SELECT m.id, m.message, m.attachment, m.file_name, m.created_at, m.edited_at, m.is_deleted, m.user_id, s.first_name AS username
            FROM messages m
            JOIN students s ON m.user_id = s.id
            WHERE m.study_group_id = :study_group_id
            ORDER BY m.created_at ASC
        ");
        $stmt->execute(['study_group_id' => $selected_group_id]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching messages for group $selected_group_id: " . $e->getMessage());
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Social Chatroom - NovaTech FET College</title>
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
        .chat-container { max-height: 500px; overflow-y: auto; }
        .message { margin-bottom: 1rem; padding-right: 40px; position: relative; }
        .message .username { font-weight: 600; }
        .message .time { font-size: 0.75rem; color: #6b7280; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .notification-dot { position: absolute; top: -5px; right: -5px; width: 12px; height: 12px; background-color: #ef4444; border-radius: 50%; }
        .new-message-indicator {
            animation: pulse 2s infinite;
            z-index: 100;
        }
        @keyframes pulse {
            0% { transform: scale(1); }
            50% { transform: scale(1.05); }
            100% { transform: scale(1); }
        }
        .typing-indicator {
            display: none;
            font-style: italic;
            color: #6b7280;
            font-size: 0.875rem;
            margin-bottom: 0.5rem;
        }
        .attachment-preview {
            max-width: 200px;
            margin-top: 5px;
            border-radius: 8px;
            border: 1px solid #e5e7eb;
        }
        .file-attachment {
            display: inline-flex;
            align-items: center;
            background: #f3f4f6;
            padding: 8px 12px;
            border-radius: 6px;
            margin-top: 5px;
            text-decoration: none;
            color: #374151;
            border: 1px solid #d1d5db;
        }
        .file-attachment:hover {
            background: #e5e7eb;
        }
        .file-attachment i {
            margin-right: 8px;
            color: #6b7280;
        }
        .attachment-container {
            margin-top: 8px;
        }
        #filePreview {
            max-width: 200px;
            max-height: 150px;
            border-radius: 8px;
            margin-top: 5px;
            display: none;
        }
        #attachmentArea {
            display: none;
            margin-bottom: 10px;
            padding: 10px;
            background: #f9fafb;
            border-radius: 8px;
            border: 1px dashed #d1d5db;
        }
        .message-actions {
            position: absolute;
            top: 0;
            right: 0;
            opacity: 0;
            transition: opacity 0.2s ease;
            background: white;
            border: 1px solid #e5e7eb;
            border-radius: 4px;
            padding: 4px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            z-index: 10;
        }
        .message:hover .message-actions {
            opacity: 1;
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
                    <h1 class="text-xl font-bold text-navy">Social Chatroom</h1>
                    <div class="flex items-center space-x-4">
                        <div class="relative">
                            <button id="notificationButton" class="text-navy relative">
                                <i class="fas fa-bell text-xl"></i>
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

        <!-- Study Groups Content -->
        <main class="container mx-auto px-6 py-8">
            <div class="grid grid-cols-1 lg:grid-cols-4 gap-6">
                <!-- Study Groups List -->
                <div class="lg:col-span-1 bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <div class="flex justify-between items-center mb-6">
                        <h2 class="text-xl font-bold text-navy">Social Chatroom</h2>
                        <button onclick="toggleCreateGroupForm()" class="text-gold hover:underline">Create Group</button>
                    </div>
                    <!-- Create Group Form -->
                    <div id="createGroupForm" class="hidden mb-6">
                        <h3 class="text-lg font-semibold text-navy mb-4">Create New Study Group</h3>
                        <?php if (!empty($errors)): ?>
                            <div class="bg-red-100 text-red-700 p-4 rounded mb-4">
                                <ul class="list-disc pl-5">
                                    <?php foreach ($errors as $error): ?>
                                        <li><?php echo htmlspecialchars($error); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>
                        <?php if ($success): ?>
                            <div class="bg-green-100 text-green-700 p-4 rounded mb-4">
                                <?php echo htmlspecialchars($success); ?>
                            </div>
                        <?php endif; ?>
                        <?php if (empty($courses)): ?>
                            <p class="text-gray-600 text-sm">You are not enrolled in any courses. <a href="enroll.php" class="text-gold hover:underline">Enroll now</a> to create groups.</p>
                        <?php else: ?>
                            <form method="POST" class="space-y-4">
                                <input type="hidden" name="create_group" value="1">
                                <div>
                                    <label for="course_id" class="block text-sm font-medium text-navy">Course</label>
                                    <select name="course_id" id="course_id" class="mt-1 block w-full border border-gray-300 rounded-md p-2 focus:ring-gold focus:border-gold">
                                        <option value="">Select a course</option>
                                        <?php foreach ($courses as $course): ?>
                                            <option value="<?php echo $course['course_id']; ?>" <?php echo isset($_POST['course_id']) && $_POST['course_id'] == $course['course_id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($course['course_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div>
                                    <label for="group_name" class="block text-sm font-medium text-navy">Group Name</label>
                                    <input type="text" name="group_name" id="group_name" value="<?php echo isset($_POST['group_name']) ? htmlspecialchars($_POST['group_name']) : ''; ?>" class="mt-1 block w-full border border-gray-300 rounded-md p-2 focus:ring-gold focus:border-gold" required>
                                </div>
                                <div>
                                    <label for="description" class="block text-sm font-medium text-navy">Description (Optional)</label>
                                    <textarea name="description" id="description" class="mt-1 block w-full border border-gray-300 rounded-md p-2 focus:ring-gold focus:border-gold"><?php echo isset($_POST['description']) ? htmlspecialchars($_POST['description']) : ''; ?></textarea>
                                </div>
                                <div class="flex justify-end space-x-2">
                                    <button type="button" onclick="toggleCreateGroupForm()" class="px-4 py-2 bg-gray-300 text-navy rounded-md hover:bg-gray-400">Cancel</button>
                                    <button type="submit" class="px-4 py-2 bg-gold text-navy rounded-md hover:bg-yellow-400">Create Group</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                    <!-- Study Groups List -->
                    <?php if (empty($courses)): ?>
                        <p class="text-gray-600">You are not enrolled in any courses. Please enroll to access social forums.</p>
                    <?php elseif (empty($study_groups)): ?>
                        <p class="text-gray-600">No study groups available for your enrolled courses (<?php echo implode(', ', array_column($courses, 'course_name')); ?>). Create one to start collaborating!</p>
                    <?php else: ?>
                        <div class="space-y-4">
                            <?php foreach ($study_groups as $group): ?>
                                <div class="block p-3 border border-gray-200 rounded-lg hover:bg-gray-50 transition <?php echo $selected_group_id == $group['id'] ? 'bg-gold text-navy' : ''; ?>">
                                    <h3 class="font-medium text-navy">
                                        <a href="study-groups.php?group_id=<?php echo $group['id']; ?>" class="hover:underline">
                                            <?php echo htmlspecialchars($group['name']); ?> - <?php echo htmlspecialchars($group['course_name']); ?>
                                        </a>
                                    </h3>
                                    <p class="text-sm text-gray-600">
                                        <?php echo $group['members_count']; ?> members • 
                                        Last active: <?php echo date('M d, H:i', strtotime($group['last_active'])); ?>
                                    </p>
                                    <?php if (!$group['is_member']): ?>
                                        <form method="POST" class="mt-2">
                                            <input type="hidden" name="join_group" value="1">
                                            <input type="hidden" name="group_id" value="<?php echo $group['id']; ?>">
                                            <button type="submit" class="text-gold hover:underline text-sm">Join Group</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Chatroom -->
                <div class="lg:col-span-3 bg-white rounded-xl shadow-lg p-6 dashboard-card">
                    <?php if ($selected_group_id && !empty($study_groups) && in_array($selected_group_id, array_column($study_groups, 'id'))): ?>
                        <h2 class="text-xl font-bold text-navy mb-6">
                            <?php echo htmlspecialchars($study_groups[array_search($selected_group_id, array_column($study_groups, 'id'))]['name']); ?> - <?php echo htmlspecialchars($study_groups[array_search($selected_group_id, array_column($study_groups, 'id'))]['course_name']); ?>
                        </h2>
                        <div id="chatContainer" class="chat-container mb-4 p-4 border border-gray-200 rounded-lg">
                            <?php foreach ($messages as $message): ?>
                                <div class="message group relative" data-message-id="<?php echo $message['id']; ?>" data-user-id="<?php echo $message['user_id'] ?? $user_id; ?>">
                                    <?php if (!$message['is_deleted'] && ($message['user_id'] ?? $user_id) == $user_id): ?>
                                        <div class="message-actions">
                                            <button onclick="editMessage(<?php echo $message['id']; ?>, '<?php echo addslashes($message['message']); ?>')" class="text-blue-600 hover:text-blue-800 p-1" title="Edit">
                                                <i class="fas fa-edit text-xs"></i>
                                            </button>
                                            <button onclick="deleteMessage(<?php echo $message['id']; ?>)" class="text-red-600 hover:text-red-800 p-1" title="Delete">
                                                <i class="fas fa-trash text-xs"></i>
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <?php if ($message['is_deleted']): ?>
                                        <div class="text-gray-500 italic text-sm">
                                            <i class="fas fa-trash mr-1"></i>Message deleted
                                        </div>
                                    <?php else: ?>
                                        <span class="username text-navy"><?php echo htmlspecialchars($message['username']); ?>:</span>
                                        <span class="text-gray-800 message-content"><?php echo htmlspecialchars($message['message']); ?></span>
                                        <?php if ($message['edited_at']): ?>
                                            <span class="text-xs text-gray-500 ml-2">(edited)</span>
                                        <?php endif; ?>
                                        <?php if (!empty($message['attachment'])): ?>
                                            <div class="attachment-container">
                                                <?php
                                                $file_ext = pathinfo($message['file_name'], PATHINFO_EXTENSION);
                                                $image_extensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'];
                                                if (in_array(strtolower($file_ext), $image_extensions)): ?>
                                                    <img src="uploads/chat_attachments/<?php echo htmlspecialchars($message['attachment']); ?>" 
                                                         alt="Attached image" 
                                                         class="attachment-preview cursor-pointer"
                                                         onclick="openImageModal('uploads/chat_attachments/<?php echo htmlspecialchars($message['attachment']); ?>')">
                                                <?php else: ?>
                                                    <a href="uploads/chat_attachments/<?php echo htmlspecialchars($message['attachment']); ?>" 
                                                       download="<?php echo htmlspecialchars($message['file_name']); ?>" 
                                                       class="file-attachment">
                                                        <i class="fas fa-file-download"></i>
                                                        <?php echo htmlspecialchars($message['file_name']); ?>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <div class="time"><?php echo date('M d, H:i', strtotime($message['created_at'])); ?></div>
                                </div>
                            <?php endforeach; ?>
                            <div id="typingIndicator" class="typing-indicator"></div>
                        </div>
                        
                        <!-- Attachment Preview Area -->
                        <div id="attachmentArea" class="attachment-area">
                            <div class="flex items-center justify-between mb-2">
                                <span class="text-sm text-gray-600">Attachment:</span>
                                <button type="button" onclick="removeAttachment()" class="text-red-500 hover:text-red-700">
                                    <i class="fas fa-times"></i>
                                </button>
                            </div>
                            <img id="filePreview" src="" alt="File preview" class="attachment-preview">
                            <div id="fileName" class="text-sm text-gray-600 mt-1"></div>
                        </div>
                        
                        <!-- Message Form with File Attachment -->
                        <form id="sendMessageForm" class="flex flex-col space-y-2" enctype="multipart/form-data">
                            <input type="hidden" name="group_id" value="<?php echo $selected_group_id; ?>">
                            <div class="flex space-x-2">
                                <input type="text" name="message" id="messageInput" class="flex-1 border p-2 rounded-lg" placeholder="Type a message...">
                                <input type="file" name="attachment" id="attachmentInput" class="hidden" accept="image/*,.pdf,.doc,.docx,.txt,.zip">
                                <button type="button" id="attachButton" class="bg-gray-200 text-navy font-bold py-2 px-4 rounded-lg hover:bg-gray-300 transition">
                                    <i class="fas fa-paperclip"></i>
                                </button>
                                <button type="submit" id="sendMessage" class="bg-gold text-navy font-bold py-2 px-4 rounded-lg hover:bg-yellow-500 transition">Send</button>
                            </div>
                        </form>
                    <?php else: ?>
                        <p class="text-gray-600">Select a study group to start chatting.</p>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <!-- Image Modal -->
    <div id="imageModal" class="fixed inset-0 bg-black bg-opacity-75 flex items-center justify-center z-50 hidden">
        <div class="max-w-4xl max-h-full">
            <img id="modalImage" src="" alt="Enlarged image" class="max-w-full max-h-full">
            <button onclick="closeImageModal()" class="absolute top-4 right-4 text-white text-2xl hover:text-gray-300">
                <i class="fas fa-times"></i>
            </button>
        </div>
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

        // Toggle create group form
        function toggleCreateGroupForm() {
            const form = document.getElementById('createGroupForm');
            form.classList.toggle('hidden');
        }

        // ========== FILE ATTACHMENT FUNCTIONALITY ==========
        const attachmentInput = document.getElementById('attachmentInput');
        const attachButton = document.getElementById('attachButton');
        const filePreview = document.getElementById('filePreview');
        const fileName = document.getElementById('fileName');
        const attachmentArea = document.getElementById('attachmentArea');
        const imageModal = document.getElementById('imageModal');
        const modalImage = document.getElementById('modalImage');

        // File attachment handling
        if (attachButton && attachmentInput) {
            attachButton.addEventListener('click', () => {
                attachmentInput.click();
            });

            attachmentInput.addEventListener('change', function(e) {
                if (this.files && this.files[0]) {
                    const file = this.files[0];
                    const validTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'text/plain', 'application/zip'];
                    const maxSize = 5 * 1024 * 1024; // 5MB

                    if (!validTypes.includes(file.type)) {
                        alert('Please select a valid file type (images, PDF, Word, text, or ZIP).');
                        this.value = '';
                        return;
                    }

                    if (file.size > maxSize) {
                        alert('File size must be less than 5MB.');
                        this.value = '';
                        return;
                    }

                    // Show file preview for images
                    if (file.type.startsWith('image/')) {
                        const reader = new FileReader();
                        reader.onload = function(e) {
                            filePreview.src = e.target.result;
                            filePreview.style.display = 'block';
                        }
                        reader.readAsDataURL(file);
                    } else {
                        filePreview.style.display = 'none';
                    }

                    fileName.textContent = file.name;
                    attachmentArea.style.display = 'block';
                }
            });
        }

        function removeAttachment() {
            attachmentInput.value = '';
            filePreview.style.display = 'none';
            fileName.textContent = '';
            attachmentArea.style.display = 'none';
        }

        function openImageModal(src) {
            modalImage.src = src;
            imageModal.classList.remove('hidden');
        }

        function closeImageModal() {
            imageModal.classList.add('hidden');
        }

        // Close modal when clicking outside the image
        imageModal.addEventListener('click', (e) => {
            if (e.target === imageModal) {
                closeImageModal();
            }
        });

        // ========== NOTIFICATION HANDLING ==========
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
                exam: 'clipboard-check',
                study_group: 'users'
            };
            return icons[type] || 'bell';
        }

        function getNotificationColor(type) {
            const colors = {
                general: 'gray-600',
                assignment: 'blue-600',
                live_lesson: 'green-600',
                exam: 'purple-600',
                study_group: 'yellow-600'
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
        setInterval(fetchNotifications, 60000); // Check every minute

        // ========== IMPROVED CHAT FUNCTIONALITY ==========
        const chatContainer = document.getElementById('chatContainer');
        const messageInput = document.getElementById('messageInput');
        const sendMessageForm = document.getElementById('sendMessageForm');
        const typingIndicator = document.getElementById('typingIndicator');
        const selectedGroupId = <?php echo json_encode($selected_group_id); ?>;
        const userId = <?php echo json_encode($user_id); ?>;
        const username = <?php echo json_encode($username); ?>;
        
        let lastMessageId = <?php echo json_encode(!empty($messages) ? max(array_column($messages, 'id')) : 0); ?>;
        let isUserTyping = false;
        let typingTimer;
        let pollingInterval = 30000; // 30 seconds
        let isPageVisible = true;
        let pollingTimeout;

        // Detect when user is typing
        if (messageInput) {
            messageInput.addEventListener('input', () => {
                isUserTyping = true;
                clearTimeout(typingTimer);
                typingTimer = setTimeout(() => {
                    isUserTyping = false;
                }, 2000); // Consider user stopped typing after 2 seconds of inactivity
            });

            messageInput.addEventListener('blur', () => {
                isUserTyping = false;
            });
        }

        // Detect page visibility
        document.addEventListener('visibilitychange', () => {
            isPageVisible = !document.hidden;
            if (isPageVisible) {
                // Page became visible, refresh messages immediately
                refreshMessages();
            }
        });

        // ========== MESSAGE EDIT/DELETE FUNCTIONS ==========
        function editMessage(messageId, currentMessage) {
            const newMessage = prompt('Edit your message:', currentMessage);
            
            if (newMessage !== null && newMessage.trim() !== '' && newMessage !== currentMessage) {
                const formData = new FormData();
                formData.append('message_id', messageId);
                formData.append('message', newMessage.trim());
                
                fetch('edit_message.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        // Update the message in the chat
                        const messageDiv = document.querySelector(`.message[data-message-id="${messageId}"]`);
                        const messageContent = messageDiv.querySelector('.message-content');
                        messageContent.textContent = newMessage.trim();
                        
                        // Add edited badge if not already there
                        if (!messageDiv.querySelector('.text-gray-500.ml-2')) {
                            messageContent.insertAdjacentHTML('afterend', '<span class="text-xs text-gray-500 ml-2">(edited)</span>');
                        }
                    } else {
                        alert('Failed to edit message: ' + data.error);
                    }
                })
                .catch(error => {
                    console.error('Error editing message:', error);
                    alert('Failed to edit message due to a network error.');
                });
            }
        }

        function deleteMessage(messageId) {
            if (confirm('Are you sure you want to delete this message?')) {
                const formData = new FormData();
                formData.append('message_id', messageId);
                
                fetch('delete_message.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        // Update the message to show as deleted
                        const messageDiv = document.querySelector(`.message[data-message-id="${messageId}"]`);
                        messageDiv.innerHTML = `
                            <div class="text-gray-500 italic text-sm">
                                <i class="fas fa-trash mr-1"></i>Message deleted
                            </div>
                            <div class="time">${new Date().toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: 'numeric', hour12: true })}</div>
                        `;
                    } else {
                        alert('Failed to delete message: ' + data.error);
                    }
                })
                .catch(error => {
                    console.error('Error deleting message:', error);
                    alert('Failed to delete message due to a network error.');
                });
            }
        }

        function addMessageToChat(msg) {
            const messageDiv = document.createElement('div');
            messageDiv.className = 'message group relative';
            messageDiv.setAttribute('data-message-id', msg.id);
            messageDiv.setAttribute('data-user-id', msg.user_id);
            
            // Check if message is deleted
            if (msg.is_deleted) {
                messageDiv.innerHTML = `
                    <div class="text-gray-500 italic text-sm">
                        <i class="fas fa-trash mr-1"></i>Message deleted
                    </div>
                    <div class="time">${new Date(msg.created_at).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: 'numeric', hour12: true })}</div>
                `;
            } else {
                let attachmentHtml = '';
                if (msg.attachment) {
                    const fileExt = msg.file_name ? msg.file_name.split('.').pop().toLowerCase() : '';
                    const imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'];
                    
                    if (imageExtensions.includes(fileExt)) {
                        attachmentHtml = `
                            <div class="attachment-container">
                                <img src="uploads/chat_attachments/${msg.attachment}" 
                                     alt="Attached image" 
                                     class="attachment-preview cursor-pointer"
                                     onclick="openImageModal('uploads/chat_attachments/${msg.attachment}')">
                            </div>
                        `;
                    } else {
                        attachmentHtml = `
                            <div class="attachment-container">
                                <a href="uploads/chat_attachments/${msg.attachment}" 
                                   download="${msg.file_name}" 
                                   class="file-attachment">
                                    <i class="fas fa-file-download"></i>
                                    ${msg.file_name}
                                </a>
                            </div>
                        `;
                    }
                }
                
                let editBadge = '';
                if (msg.edited_at) {
                    editBadge = `<span class="text-xs text-gray-500 ml-2">(edited)</span>`;
                }
                
                // Show edit/delete buttons only for user's own messages
                let actionButtons = '';
                if (msg.user_id == userId) {
                    actionButtons = `
                        <div class="message-actions">
                            <button onclick="editMessage(${msg.id}, '${msg.message.replace(/'/g, "\\'")}')" class="text-blue-600 hover:text-blue-800 p-1" title="Edit">
                                <i class="fas fa-edit text-xs"></i>
                            </button>
                            <button onclick="deleteMessage(${msg.id})" class="text-red-600 hover:text-red-800 p-1" title="Delete">
                                <i class="fas fa-trash text-xs"></i>
                            </button>
                        </div>
                    `;
                }
                
                messageDiv.innerHTML = `
                    ${actionButtons}
                    <span class="username text-navy">${msg.username}:</span>
                    <span class="text-gray-800 message-content">${msg.message}</span>
                    ${editBadge}
                    ${attachmentHtml}
                    <div class="time">${new Date(msg.created_at).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: 'numeric', hour12: true })}</div>
                `;
            }
            
            chatContainer.insertBefore(messageDiv, typingIndicator);
            
            // Only auto-scroll if user is near bottom
            const isNearBottom = chatContainer.scrollHeight - chatContainer.clientHeight <= chatContainer.scrollTop + 100;
            if (isNearBottom) {
                chatContainer.scrollTop = chatContainer.scrollHeight;
            } else if (msg.user_id != userId && !msg.is_deleted) {
                showNewMessageIndicator();
            }
        }

        function showNewMessageIndicator() {
            // Remove existing indicator
            const existingIndicator = document.getElementById('newMessageIndicator');
            if (existingIndicator) {
                existingIndicator.remove();
            }

            const indicator = document.createElement('div');
            indicator.id = 'newMessageIndicator';
            indicator.className = 'fixed bottom-20 right-6 bg-gold text-navy px-3 py-1 rounded-full text-sm shadow-lg cursor-pointer new-message-indicator';
            indicator.textContent = 'New messages';
            indicator.onclick = () => {
                chatContainer.scrollTop = chatContainer.scrollHeight;
                indicator.remove();
            };
            document.body.appendChild(indicator);
            
            // Auto-remove after 5 seconds
            setTimeout(() => {
                if (indicator.parentNode) {
                    indicator.remove();
                }
            }, 5000);
        }

        function refreshMessages() {
            // Don't refresh if user is typing or page is not visible
            if (isUserTyping || !isPageVisible) {
                pollingTimeout = setTimeout(refreshMessages, 5000); // Check again in 5 seconds
                return;
            }
            
            fetch(`get_messages.php?group_id=${selectedGroupId}&last_id=${lastMessageId}&_=${Date.now()}`)
                .then(response => response.json())
                .then(messages => {
                    if (messages.length > 0) {
                        let hasNewMessages = false;
                        messages.forEach(msg => {
                            if (!document.querySelector(`.message[data-message-id="${msg.id}"]`)) {
                                addMessageToChat(msg);
                                lastMessageId = Math.max(lastMessageId, parseInt(msg.id));
                                hasNewMessages = true;
                            }
                        });
                        
                        // If new messages arrived, check again sooner
                        pollingTimeout = setTimeout(refreshMessages, hasNewMessages ? 10000 : pollingInterval);
                    } else {
                        // No new messages, wait longer
                        pollingTimeout = setTimeout(refreshMessages, pollingInterval);
                    }
                })
                .catch(error => {
                    console.error('Error refreshing messages:', error);
                    // On error, wait longer before retrying
                    pollingTimeout = setTimeout(refreshMessages, 60000);
                });
        }

        // Message sending with file attachment
        if (sendMessageForm) {
            sendMessageForm.addEventListener('submit', (e) => {
                e.preventDefault();
                const message = messageInput.value.trim();
                const attachment = attachmentInput.files[0];
                
                if (!message && !attachment) {
                    alert('Please enter a message or attach a file.');
                    return;
                }

                const formData = new FormData(sendMessageForm);
                
                fetch('send_message.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        messageInput.value = '';
                        removeAttachment(); // Clear attachment after sending
                        
                        // Add the message to chat immediately
                        if (data.message_id) {
                            addMessageToChat({
                                id: data.message_id,
                                username: username,
                                message: message,
                                attachment: data.attachment || null,
                                file_name: data.file_name || null,
                                created_at: new Date().toISOString(),
                                user_id: userId,
                                is_deleted: 0,
                                edited_at: null
                            });
                            lastMessageId = Math.max(lastMessageId, parseInt(data.message_id));
                        }
                    } else {
                        console.error('Error sending message:', data.error);
                        alert('Failed to send message: ' + data.error);
                    }
                })
                .catch(error => {
                    console.error('Error sending message:', error);
                    alert('Failed to send message due to a network error.');
                });
            });
        }

        // Initialize chat if group is selected
        if (selectedGroupId && <?php echo json_encode(in_array($selected_group_id, array_column($study_groups, 'id'))); ?>) {
            refreshMessages();
        }

        // Clean up on page unload
        window.addEventListener('beforeunload', () => {
            if (pollingTimeout) {
                clearTimeout(pollingTimeout);
            }
        });
    </script>
</body>
</html>