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
$package = $_SESSION['package_selected'] ?? 'Basic';
$features = $package_features[$package]['features'] ?? ['courses', 'past_papers'];

// Check if progress_tracking feature is available
if (!in_array('progress_tracking', $features)) {
    error_log("User $user_id attempted to access progress tracking without permission");
    header("Location: student-dashboard.php");
    exit;
}

// Handle target progress form submission
$success_message = '';
$error_message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['course_id'], $_POST['target_progress'])) {
    $course_id = filter_input(INPUT_POST, 'course_id', FILTER_VALIDATE_INT);
    $target_progress = filter_input(INPUT_POST, 'target_progress', FILTER_VALIDATE_INT);
    
    if ($course_id && $target_progress !== false && $target_progress >= 0 && $target_progress <= 100) {
        try {
            $stmt = $pdo->prepare("UPDATE enrollments SET target_progress = :target_progress WHERE user_id = :user_id AND course_id = :course_id");
            $stmt->execute([
                'target_progress' => $target_progress,
                'user_id' => $user_id,
                'course_id' => $course_id
            ]);
            if ($stmt->rowCount() > 0) {
                $success_message = "Target updated successfully!";
            } else {
                $error_message = "No enrollment found for this course.";
            }
        } catch (PDOException $e) {
            error_log("Error updating target progress for user $user_id, course $course_id: " . $e->getMessage());
            $error_message = "Failed to update target. Please try again.";
        }
    } else {
        $error_message = "Invalid target value. Please enter a number between 0 and 100.";
    }
}

// Fetch enrolled courses for progress and sidebar display
$courses = [];
try {
    $stmt = $pdo->prepare("
        SELECT e.course_id, c.course_name, e.progress, e.target_progress 
        FROM enrollments e 
        JOIN courses c ON e.course_id = c.id 
        WHERE e.user_id = :user_id
    ");
    $stmt->execute(['user_id' => $user_id]);
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching enrollments for user $user_id: " . $e->getMessage());
    $courses = [];
}

// Fetch quiz performance data
$quiz_performance = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            c.id as course_id,
            c.course_name,
            cc.id as quiz_id,
            cc.title as quiz_title,
            lqa.final_percentage as score,
            lqa.submitted_at,
            lqa.teacher_feedback,
            lqa.grading_status
        FROM lockdown_quiz_attempts lqa
        JOIN course_content cc ON lqa.content_id = cc.id
        JOIN courses c ON lqa.course_id = c.id
        WHERE lqa.user_id = :user_id 
        AND lqa.submitted_at IS NOT NULL
        AND lqa.final_percentage IS NOT NULL
        ORDER BY lqa.submitted_at DESC
    ");
    $stmt->execute(['user_id' => $user_id]);
    $quiz_performance = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching quiz performance for user $user_id: " . $e->getMessage());
    $quiz_performance = [];
}

// Fetch mock exam performance data
$mock_exam_performance = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            me.course_id,
            c.course_name,
            me.id as exam_id,
            me.title as exam_title,
            mea.score,
            mea.completed_at as submitted_at,
            mea.teacher_feedback,
            mea.marking_status
        FROM mock_exam_attempts mea
        JOIN mock_exams me ON mea.exam_id = me.id
        JOIN courses c ON me.course_id = c.id
        WHERE mea.user_id = :user_id 
        AND mea.completed_at IS NOT NULL
        AND mea.score IS NOT NULL
        ORDER BY mea.completed_at DESC
    ");
    $stmt->execute(['user_id' => $user_id]);
    $mock_exam_performance = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching mock exam performance for user $user_id: " . $e->getMessage());
    $mock_exam_performance = [];
}

// Combine all test data for analytics
$all_performance_data = [];
foreach ($quiz_performance as $quiz) {
    $all_performance_data[] = [
        'course_id' => $quiz['course_id'],
        'course_name' => $quiz['course_name'],
        'type' => 'Quiz',
        'title' => $quiz['quiz_title'],
        'score' => $quiz['score'],
        'date' => $quiz['submitted_at'],
        'feedback' => $quiz['teacher_feedback'],
        'status' => $quiz['grading_status']
    ];
}

foreach ($mock_exam_performance as $exam) {
    $all_performance_data[] = [
        'course_id' => $exam['course_id'],
        'course_name' => $exam['course_name'],
        'type' => 'Mock Exam',
        'title' => $exam['exam_title'],
        'score' => $exam['score'],
        'date' => $exam['submitted_at'],
        'feedback' => $exam['teacher_feedback'],
        'status' => $exam['marking_status']
    ];
}

// Calculate average scores per course for chart and summary
$course_averages = [];
$course_test_counts = [];
foreach ($courses as $course) {
    $course_id = $course['course_id'];
    $course_scores = array_filter($all_performance_data, function($item) use ($course_id) {
        return $item['course_id'] == $course_id;
    });
    
    if (!empty($course_scores)) {
        $total_score = 0;
        foreach ($course_scores as $score) {
            $total_score += $score['score'];
        }
        $average_score = $total_score / count($course_scores);
        $course_averages[$course_id] = round($average_score, 2);
        $course_test_counts[$course_id] = count($course_scores);
    } else {
        $course_averages[$course_id] = 0;
        $course_test_counts[$course_id] = 0;
    }
}

// Calculate progress towards target (percentage of target achieved)
$course_progress_towards_target = [];
foreach ($courses as $course) {
    $course_id = $course['course_id'];
    $average_score = $course_averages[$course_id] ?? 0;
    $target = $course['target_progress'] ?? 85;
    
    if ($target > 0) {
        // Calculate what percentage of the target has been achieved
        $progress_towards_target = ($average_score / $target) * 100;
        // Cap at 100% if average exceeds target
        $progress_towards_target = min($progress_towards_target, 100);
    } else {
        $progress_towards_target = 0;
    }
    
    $course_progress_towards_target[$course_id] = round($progress_towards_target, 2);
}

// Function to get progress bar color based on progress towards target
function getProgressBarColor($progress) {
    if ($progress >= 70) return 'bg-green-500';
    if ($progress >= 41) return 'bg-orange-500';
    return 'bg-red-500';
}

// Function to get pass code based on score
function getPassCode($score) {
    if ($score >= 80) return 'A';
    if ($score >= 40) return 'P';
    return 'F';
}

// Function to get pass code color
function getPassCodeColor($score) {
    if ($score >= 80) return 'text-green-600 bg-green-100';
    if ($score >= 40) return 'text-blue-600 bg-blue-100';
    return 'text-red-600 bg-red-100';
}

// Function to get pass code description
function getPassCodeDescription($code) {
    switch($code) {
        case 'A': return 'Achieved (80% and above)';
        case 'P': return 'Passed (40% - 79%)';
        case 'F': return 'Failed (Below 40%)';
        default: return 'Not Graded';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Progress Tracking - NovaTech FET College</title>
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
        .notification-dot { position: absolute; top: -5px; right: -5px; width: 12px; height: 12px; background-color: #ef4444; border-radius: 50%; }
        .progress-bar { transition: width 1s ease-in-out; }
        .progress-container { padding: 0.5rem 0; }
        #performanceChart { max-height: 200px; }
        .pass-code { 
            display: inline-block; 
            width: 24px; 
            height: 24px; 
            border-radius: 50%; 
            text-align: center; 
            line-height: 24px; 
            font-weight: bold; 
            font-size: 12px;
        }
        .target-line {
            position: absolute;
            height: 100%;
            width: 2px;
            background-color: #1e40af;
            top: 0;
        }
        .progress-explanation {
            font-size: 0.75rem;
            color: #6b7280;
            margin-top: 0.25rem;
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
                    <h1 class="text-xl font-bold text-navy">Progress Tracking</h1>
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

        <!-- Progress Tracking Content -->
        <main class="container mx-auto px-6 py-4">
            <!-- Target Section -->
            <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card mb-6">
                <h2 class="text-lg font-bold text-navy mb-4">Target</h2>
                <?php if (!empty($success_message)): ?>
                    <p class="text-green-600 text-sm mb-2"><?php echo htmlspecialchars($success_message); ?></p>
                <?php endif; ?>
                <?php if (!empty($error_message)): ?>
                    <p class="text-red-600 text-sm mb-2"><?php echo htmlspecialchars($error_message); ?></p>
                <?php endif; ?>
                <?php if (empty($courses)): ?>
                    <p class="text-gray-600 text-sm">You are not enrolled in any courses yet. <a href="enroll.php" class="text-gold hover:underline">Enroll now</a>.</p>
                <?php else: ?>
                    <div class="grid grid-cols-1 gap-3">
                        <?php foreach ($courses as $course): 
                            $course_id = $course['course_id'];
                            $average_score = $course_averages[$course_id] ?? 0;
                            $target = $course['target_progress'] ?? 85;
                            $progress_towards_target = $course_progress_towards_target[$course_id] ?? 0;
                            $progress_color = getProgressBarColor($progress_towards_target);
                            $test_count = $course_test_counts[$course_id] ?? 0;
                        ?>
                        <div class="progress-container">
                            <div class="flex justify-between items-center mb-1">
                                <h3 class="font-semibold text-navy text-sm"><?php echo htmlspecialchars($course['course_name']); ?></h3>
                                <form method="POST" class="flex items-center">
                                    <input type="hidden" name="course_id" value="<?php echo $course['course_id']; ?>">
                                    <input type="number" name="target_progress" min="0" max="100" value="<?php echo $target; ?>" class="w-16 p-1 border border-gray-300 rounded text-sm" placeholder="Target %">
                                    <button type="submit" class="ml-2 bg-navy text-white text-xs py-1 px-2 rounded hover:bg-opacity-90">Set Target</button>
                                </form>
                            </div>
                            <div class="w-full bg-gray-200 rounded-full h-2 mb-1 relative">
                                <div class="<?php echo $progress_color; ?> h-2 rounded-full progress-bar" style="width: <?php echo $progress_towards_target; ?>%"></div>
                                <div class="target-line" style="left: 100%"></div>
                            </div>
                            <div class="flex justify-between text-xs text-gray-600">
                                <span>
                                    Progress: <?php echo $progress_towards_target; ?>% 
                                    <span class="text-gray-500">(Avg: <?php echo $average_score; ?>%)</span>
                                </span>
                                <span class="text-blue-600 font-semibold">Target: <?php echo $target; ?>%</span>
                            </div>
                            <div class="progress-explanation">
                                <?php if ($test_count > 0): ?>
                                    Based on average of <?php echo $test_count; ?> test(s): <?php echo $average_score; ?>% of <?php echo $target; ?>% target
                                <?php else: ?>
                                    No test data available yet
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Performance Analytics Section -->
            <?php if (!empty($courses)): ?>
            <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card mb-6">
                <h2 class="text-lg font-bold text-navy mb-4">Performance Analytics</h2>
                <div class="mb-4">
                    <h3 class="text-md font-semibold text-navy mb-2">Average Test Scores by Subject</h3>
                    <canvas id="performanceChart" width="100%" height="300"></canvas>
                </div>
            </div>
            <?php endif; ?>

            <!-- Pass Code System Explanation -->
            <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card mb-6">
                <h2 class="text-lg font-bold text-navy mb-4">Grading System</h2>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div class="text-center p-4 border border-green-200 rounded-lg bg-green-50">
                        <div class="pass-code text-green-600 bg-green-100 mx-auto mb-2">A</div>
                        <h3 class="font-semibold text-green-700">Achieved</h3>
                        <p class="text-sm text-gray-600">80% and above</p>
                        <p class="text-xs text-gray-500 mt-1">Excellent performance</p>
                    </div>
                    <div class="text-center p-4 border border-blue-200 rounded-lg bg-blue-50">
                        <div class="pass-code text-blue-600 bg-blue-100 mx-auto mb-2">P</div>
                        <h3 class="font-semibold text-blue-700">Passed</h3>
                        <p class="text-sm text-gray-600">40% - 79%</p>
                        <p class="text-xs text-gray-500 mt-1">Satisfactory performance</p>
                    </div>
                    <div class="text-center p-4 border border-red-200 rounded-lg bg-red-50">
                        <div class="pass-code text-red-600 bg-red-100 mx-auto mb-2">F</div>
                        <h3 class="font-semibold text-red-700">Failed</h3>
                        <p class="text-sm text-gray-600">Below 40%</p>
                        <p class="text-xs text-gray-500 mt-1">Needs improvement</p>
                    </div>
                </div>
            </div>

            <!-- Progress Color Legend -->
            <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card mb-6">
                <h2 class="text-lg font-bold text-navy mb-4">Progress Color Guide</h2>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div class="flex items-center p-3 border border-red-200 rounded-lg bg-red-50">
                        <div class="w-4 h-4 bg-red-500 rounded mr-3"></div>
                        <div>
                            <h3 class="font-semibold text-red-700">0-40% Progress</h3>
                            <p class="text-sm text-gray-600">Needs significant improvement</p>
                        </div>
                    </div>
                    <div class="flex items-center p-3 border border-orange-200 rounded-lg bg-orange-50">
                        <div class="w-4 h-4 bg-orange-500 rounded mr-3"></div>
                        <div>
                            <h3 class="font-semibold text-orange-700">41-70% Progress</h3>
                            <p class="text-sm text-gray-600">Making good progress</p>
                        </div>
                    </div>
                    <div class="flex items-center p-3 border border-green-200 rounded-lg bg-green-50">
                        <div class="w-4 h-4 bg-green-500 rounded mr-3"></div>
                        <div>
                            <h3 class="font-semibold text-green-700">71-100% Progress</h3>
                            <p class="text-sm text-gray-600">Excellent progress toward target</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Individual Test Results Section -->
            <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card">
                <h2 class="text-lg font-bold text-navy mb-4">Individual Test Results</h2>
                
                <!-- Average Results per Subject -->
                <div class="mb-6">
                    <h3 class="text-md font-semibold text-navy mb-3">Average Results per Subject</h3>
                    <?php if (empty($course_averages) || array_sum($course_averages) == 0): ?>
                        <p class="text-gray-600 text-sm">No test results available to calculate averages.</p>
                    <?php else: ?>
                        <div class="overflow-x-auto">
                            <table class="min-w-full bg-white border border-gray-200">
                                <thead>
                                    <tr class="bg-gray-100">
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Subject</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Average Score</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Pass Code</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Tests Completed</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Target</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Progress Towards Target</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($courses as $course): 
                                        $course_id = $course['course_id'];
                                        $average_score = $course_averages[$course_id] ?? 0;
                                        $test_count = $course_test_counts[$course_id] ?? 0;
                                        $target = $course['target_progress'] ?? 85;
                                        $progress_towards_target = $course_progress_towards_target[$course_id] ?? 0;
                                        $status = $average_score >= $target ? 'On Target' : 'Below Target';
                                        $status_color = $average_score >= $target ? 'text-green-600' : 'text-red-600';
                                    ?>
                                    <tr class="hover:bg-gray-50">
                                        <td class="py-2 px-4 border-b text-sm font-medium"><?php echo htmlspecialchars($course['course_name']); ?></td>
                                        <td class="py-2 px-4 border-b text-sm"><?php echo $average_score; ?>%</td>
                                        <td class="py-2 px-4 border-b">
                                            <?php if ($test_count > 0): ?>
                                            <span class="pass-code <?php echo getPassCodeColor($average_score); ?>">
                                                <?php echo getPassCode($average_score); ?>
                                            </span>
                                            <?php else: ?>
                                            <span class="text-gray-400 text-sm">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="py-2 px-4 border-b text-sm"><?php echo $test_count; ?></td>
                                        <td class="py-2 px-4 border-b text-sm text-blue-600 font-semibold"><?php echo $target; ?>%</td>
                                        <td class="py-2 px-4 border-b text-sm">
                                            <div class="flex items-center">
                                                <div class="w-16 bg-gray-200 rounded-full h-2 mr-2">
                                                    <div class="<?php echo getProgressBarColor($progress_towards_target); ?> h-2 rounded-full" style="width: <?php echo $progress_towards_target; ?>%"></div>
                                                </div>
                                                <span><?php echo $progress_towards_target; ?>%</span>
                                            </div>
                                        </td>
                                        <td class="py-2 px-4 border-b text-sm <?php echo $status_color; ?> font-medium"><?php echo $status; ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
                
                <!-- Quiz Results -->
                <div class="mb-6">
                    <h3 class="text-md font-semibold text-navy mb-3">Quiz Results</h3>
                    <?php if (empty($quiz_performance)): ?>
                        <p class="text-gray-600 text-sm">No quiz results available yet.</p>
                    <?php else: ?>
                        <div class="overflow-x-auto">
                            <table class="min-w-full bg-white border border-gray-200">
                                <thead>
                                    <tr class="bg-gray-100">
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Subject</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Quiz Title</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Score</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Pass Code</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Date</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Teacher Remarks</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($quiz_performance as $quiz): ?>
                                    <tr class="hover:bg-gray-50">
                                        <td class="py-2 px-4 border-b text-sm"><?php echo htmlspecialchars($quiz['course_name']); ?></td>
                                        <td class="py-2 px-4 border-b text-sm"><?php echo htmlspecialchars($quiz['quiz_title']); ?></td>
                                        <td class="py-2 px-4 border-b text-sm"><?php echo $quiz['score']; ?>%</td>
                                        <td class="py-2 px-4 border-b">
                                            <span class="pass-code <?php echo getPassCodeColor($quiz['score']); ?>">
                                                <?php echo getPassCode($quiz['score']); ?>
                                            </span>
                                        </td>
                                        <td class="py-2 px-4 border-b text-sm"><?php echo date('M j, Y', strtotime($quiz['submitted_at'])); ?></td>
                                        <td class="py-2 px-4 border-b text-sm">
                                            <?php 
                                            if (!empty($quiz['teacher_feedback'])) {
                                                echo htmlspecialchars($quiz['teacher_feedback']);
                                            } else {
                                                echo '<span class="text-gray-400">No remarks</span>';
                                            }
                                            ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Mock Exam Results -->
                <div>
                    <h3 class="text-md font-semibold text-navy mb-3">Mock Exam Results</h3>
                    <?php if (empty($mock_exam_performance)): ?>
                        <p class="text-gray-600 text-sm">No mock exam results available yet.</p>
                    <?php else: ?>
                        <div class="overflow-x-auto">
                            <table class="min-w-full bg-white border border-gray-200">
                                <thead>
                                    <tr class="bg-gray-100">
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Subject</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Exam Title</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Score</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Pass Code</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Date</th>
                                        <th class="py-2 px-4 border-b text-left text-sm font-medium text-gray-700">Teacher Remarks</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($mock_exam_performance as $exam): ?>
                                    <tr class="hover:bg-gray-50">
                                        <td class="py-2 px-4 border-b text-sm"><?php echo htmlspecialchars($exam['course_name']); ?></td>
                                        <td class="py-2 px-4 border-b text-sm"><?php echo htmlspecialchars($exam['exam_title']); ?></td>
                                        <td class="py-2 px-4 border-b text-sm"><?php echo $exam['score']; ?>%</td>
                                        <td class="py-2 px-4 border-b">
                                            <span class="pass-code <?php echo getPassCodeColor($exam['score']); ?>">
                                                <?php echo getPassCode($exam['score']); ?>
                                            </span>
                                        </td>
                                        <td class="py-2 px-4 border-b text-sm"><?php echo date('M j, Y', strtotime($exam['submitted_at'])); ?></td>
                                        <td class="py-2 px-4 border-b text-sm">
                                            <?php 
                                            if (!empty($exam['teacher_feedback'])) {
                                                echo htmlspecialchars($exam['teacher_feedback']);
                                            } else {
                                                echo '<span class="text-gray-400">No remarks</span>';
                                            }
                                            ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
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

        // Notification handling
        const notificationButton = document.getElementById('notificationButton');
        const notificationDropdown = document.getElementById('notificationDropdown');
        const notificationList = document.getElementById('notificationList');
        const notificationDot = document.getElementById('notificationDot');

        // Toggle dropdown
        notificationButton.addEventListener('click', () => {
            notificationDropdown.classList.toggle('hidden');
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

        // Animate progress bars
        document.querySelectorAll('.progress-bar').forEach(bar => {
            const width = bar.style.width;
            bar.style.width = '0';
            setTimeout(() => {
                bar.style.width = width;
            }, 500);
        });

        // Performance Chart
        <?php if (!empty($courses) && !empty($course_averages)): ?>
        const ctx = document.getElementById('performanceChart').getContext('2d');
        const performanceChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels: [<?php echo "'" . implode("', '", array_column($courses, 'course_name')) . "'"; ?>],
                datasets: [{
                    label: 'Average Test Score',
                    data: [<?php 
                        $averages = [];
                        foreach ($courses as $course) {
                            $averages[] = $course_averages[$course['course_id']] ?? 0;
                        }
                        echo implode(', ', $averages);
                    ?>],
                    backgroundColor: '#fbbf24',
                    borderColor: '#f59e0b',
                    borderWidth: 1
                }, {
                    label: 'Target',
                    data: [<?php 
                        $targets = [];
                        foreach ($courses as $course) {
                            $targets[] = $course['target_progress'] ?? 85;
                        }
                        echo implode(', ', $targets);
                    ?>],
                    type: 'line',
                    borderColor: '#1e40af',
                    backgroundColor: 'transparent',
                    borderWidth: 2,
                    pointBackgroundColor: '#1e40af',
                    pointBorderColor: '#1e40af',
                    pointRadius: 4,
                    fill: false
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: {
                        beginAtZero: true,
                        max: 100,
                        ticks: {
                            callback: function(value) {
                                return value + '%';
                            }
                        }
                    }
                },
                plugins: {
                    legend: {
                        position: 'top',
                        labels: {
                            font: {
                                size: 12
                            }
                        }
                    },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                if (context.dataset.label === 'Average Test Score') {
                                    return `Average Score: ${context.parsed.y}%`;
                                } else {
                                    return `Target: ${context.parsed.y}%`;
                                }
                            }
                        }
                    }
                }
            }
        });
        <?php endif; ?>
    </script>
</body>
</html>