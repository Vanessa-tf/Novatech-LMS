<?php
// mock_exams_cont_dev.php - Fixed to match database structure
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'includes/config.php';
require_once 'models/MockExams.php';
require_once 'models/Course.php';

requireRole('content');

// Helper function for deadline status
function getMarkingDeadlineStatus($deadline, $marking_type) {
    if ($marking_type !== 'teacher' || !$deadline) return null;
    
    $now = new DateTime();
    $deadlineDate = new DateTime($deadline);
    $diff = $now->diff($deadlineDate);
    $hoursRemaining = ($diff->days * 24) + $diff->h;
    
    if ($deadlineDate < $now) {
        return ['status' => 'overdue', 'class' => 'bg-red-100 text-red-800', 'icon' => 'exclamation-triangle', 'text' => 'OVERDUE'];
    } elseif ($hoursRemaining <= 24) {
        return ['status' => 'critical', 'class' => 'bg-orange-100 text-orange-800', 'icon' => 'clock', 'text' => $hoursRemaining . 'h left'];
    } elseif ($hoursRemaining <= 72) {
        return ['status' => 'warning', 'class' => 'bg-yellow-100 text-yellow-800', 'icon' => 'clock', 'text' => $diff->days . 'd ' . $diff->h . 'h left'];
    } else {
        return ['status' => 'ok', 'class' => 'bg-green-100 text-green-800', 'icon' => 'check-circle', 'text' => 'Due ' . $deadlineDate->format('M j')];
    }
}

$mockExam = new MockExam();
$course = new Course();
$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // Handle exam creation - questions stored as JSON
    if (isset($_POST['action']) && $_POST['action'] === 'create') {
        // Decode questions JSON
        $questions = isset($_POST['questions_json']) ? json_decode($_POST['questions_json'], true) : [];
        
        $examData = [
            'course_id' => (int)$_POST['course_id'],
            'title' => trim($_POST['title']),
            'description' => trim($_POST['description']),
            'questions' => $questions,
            'duration' => (int)$_POST['duration'],
            'marking_type' => $_POST['marking_type'] ?? 'auto',
            'is_active' => isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1,
            'start_date' => $_POST['start_date'] ?? date('Y-m-d'),
            'marking_deadline' => !empty($_POST['marking_deadline']) ? $_POST['marking_deadline'] : null
        ];
        
        $result = $mockExam->create($examData);
        $flash = ['text' => $result['success'] ? 'Mock exam created successfully!' : $result['error'], 'type' => $result['success'] ? 'success' : 'error'];
    }
    
    // Handle exam update
    if (isset($_POST['action']) && $_POST['action'] === 'update') {
        $questions = isset($_POST['questions_json']) ? json_decode($_POST['questions_json'], true) : [];
        
        $examData = [
            'title' => trim($_POST['title']),
            'description' => trim($_POST['description']),
            'questions' => $questions,
            'duration' => (int)$_POST['duration'],
            'marking_type' => $_POST['marking_type'],
            'is_active' => (int)$_POST['is_active'],
            'marking_deadline' => !empty($_POST['marking_deadline']) ? $_POST['marking_deadline'] : null
        ];
        
        $result = $mockExam->update($_POST['exam_id'], $examData);
        $flash = ['text' => $result['success'] ? 'Mock exam updated successfully!' : $result['error'], 'type' => $result['success'] ? 'success' : 'error'];
    }
    
    // Handle exam deletion
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $result = $mockExam->delete($_POST['exam_id']);
        $flash = ['text' => $result['success'] ? 'Mock exam deleted successfully!' : $result['error'], 'type' => $result['success'] ? 'success' : 'error'];
    }
}

$user_id = $_SESSION['user_id'];
$display_name = $_SESSION['first_name'] . ' ' . $_SESSION['last_name'];
$initials = strtoupper(substr($_SESSION['first_name'], 0, 1) . substr($_SESSION['last_name'], 0, 1));

// Get filter parameters
$filters = [];
if (!empty($_GET['course_id'])) {
    $filters['course_id'] = (int)$_GET['course_id'];
}
if (isset($_GET['is_active'])) {
    $filters['is_active'] = (int)$_GET['is_active'];
}
if (!empty($_GET['search'])) {
    $filters['search'] = $_GET['search'];
}

$all_courses = $course->getAll();
$mock_exams = $mockExam->getAll($filters);
$total_exams = count($mock_exams);

// Calculate active and inactive counts
$active_exams = count(array_filter($mock_exams, function($exam) {
    return $exam['is_active'] == 1;
}));

$inactive_exams = count(array_filter($mock_exams, function($exam) {
    return $exam['is_active'] == 0;
}));

foreach ($mock_exams as &$exam) {
    // Decode questions JSON and count them
    $questions = json_decode($exam['questions'] ?? '[]', true);
    $exam['question_count'] = is_array($questions) ? count($questions) : 0;
    
    // Get attempt count from database (already in query)
    $exam['attempt_count'] = $exam['attempt_count'] ?? 0;
}
unset($exam);
   
$total_attempts = array_sum(array_column($mock_exams, 'attempt_count'));
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mock Exams - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --navy: #1e3a6c;
            --gold: #fbbf24;
            --beige: #f5f5dc;
            --purple: #7c3aed;
        }
        body { font-family: 'Poppins', sans-serif; }
        .bg-navy { background-color: var(--navy); }
        .bg-gold { background-color: var(--gold); }
        .bg-beige { background-color: var(--beige); }
        .bg-purple { background-color: var(--purple); }
        .text-navy { color: var(--navy); }
        .exam-card { 
            transition: transform 0.3s ease, box-shadow 0.3s ease; 
            border-radius: 1rem;
        }
        .exam-card:hover { 
            transform: translateY(-2px); 
            box-shadow: 0 8px 16px rgba(0, 0, 0, 0.1); 
        }
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .question-builder { border: 2px dashed #d1d5db; padding: 1rem; border-radius: 0.5rem; }

        /* Notification Widget Styles */
        .notification-dropdown {
            display: none;
            position: absolute;
            top: 100%;
            right: 0;
            width: 400px;
            max-height: 500px;
            overflow-y: auto;
            background: white;
            border-radius: 8px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.15);
            z-index: 1000;
            margin-top: 10px;
        }

        .notification-dropdown.active {
            display: block;
        }

        .notification-item {
            padding: 12px 16px;
            border-bottom: 1px solid #e5e7eb;
            cursor: pointer;
            transition: background-color 0.2s;
        }

        .notification-item:hover {
            background-color: #f9fafb;
        }

        .notification-item.unread {
            background-color: #fef3c7;
            border-left: 3px solid var(--gold);
        }

        .notification-icon {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
        }

        .notification-badge {
            position: absolute;
            top: -5px;
            right: -5px;
            background: #ef4444;
            color: white;
            border-radius: 10px;
            padding: 2px 6px;
            font-size: 11px;
            font-weight: bold;
            min-width: 18px;
            text-align: center;
        }

        .filter-tab {
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 13px;
            color: #6b7280;
            background: transparent;
            border: none;
            cursor: pointer;
            transition: all 0.2s;
        }

        .filter-tab:hover {
            background: #e5e7eb;
        }

        .filter-tab.active {
            background: var(--gold);
            color: var(--navy);
            font-weight: 600;
        }
    </style>
</head>
<body class="bg-beige">
    <div class="overlay" id="overlay"></div>
    
    <!-- Sidebar -->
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
                    <div class="w-12 h-12 bg-purple rounded-full flex items-center justify-center mr-3">
                        <span class="text-white font-bold"><?php echo htmlspecialchars($initials); ?></span>
                    </div>
                    <div>
                        <h3 class="font-semibold"><?php echo htmlspecialchars($display_name); ?></h3>
                        <p class="text-sm mt-1">Content Developer</p>
                    </div>
                </div>
            </div>
            <nav>
                <ul class="space-y-2">
                    <li><a href="content_dashboard.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-tachometer-alt mr-3"></i><span>Dashboard</span></a></li>
                    <li><a href="course_content_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-book mr-3"></i><span>Courses</span></a></li>
                    <li><a href="mock_exams_cont_dev.php" class="flex items-center p-2 rounded-lg bg-purple text-white"><i class="fas fa-file-alt mr-3"></i><span>Mock Exams</span></a></li>
                    <li><a href="study_materials_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-book-open mr-3"></i><span>Study Materials</span></a></li>
                    <li><a href="past_papers_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-file-pdf mr-3"></i><span>Past Papers</span></a></li>
                    <li><a href="settings_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-cog mr-3"></i><span>Settings</span></a></li>
                    <li><a href="logout.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-sign-out-alt mr-3"></i><span>Logout</span></a></li>
                </ul>
            </nav>
        </div>
    </div>

    <!-- Main Content -->
    <div class="md:ml-64">
        <header class="bg-white shadow-md">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars"></i></button>
                    <h1 class="text-xl font-bold text-navy">Mock Exams Management</h1>
                    <div class="flex items-center space-x-4">
                        <button class="bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition" onclick="openCreateModal()">
                            <i class="fas fa-plus mr-2"></i>Create Exam
                        </button>
                        
                        <!-- Real-time Notification Widget -->
                        <div class="relative" id="notificationWidget">
                            <!-- Bell Icon with Badge -->
                            <button onclick="toggleNotifications()" class="relative p-2 text-navy hover:text-gold transition">
                                <i class="fas fa-bell text-2xl"></i>
                                <span id="notificationBadge" class="notification-badge" style="display: none;">0</span>
                            </button>

                            <!-- Notification Dropdown -->
                            <div id="notificationDropdown" class="notification-dropdown">
                                <!-- Header -->
                                <div class="p-4 border-b border-gray-200 bg-gray-50">
                                    <div class="flex justify-between items-center">
                                        <h3 class="font-bold text-navy">Notifications</h3>
                                        <button onclick="markAllAsRead()" class="text-sm text-gold hover:text-yellow-600 font-semibold">
                                            Mark all read
                                        </button>
                                    </div>
                                    <!-- Filter Tabs -->
                                    <div class="flex space-x-2 mt-3">
                                        <button onclick="filterNotifications('all')" class="filter-tab active" data-filter="all">
                                            All
                                        </button>
                                        <button onclick="filterNotifications('unread')" class="filter-tab" data-filter="unread">
                                            Unread
                                        </button>
                                    </div>
                                </div>

                                <!-- Notifications List -->
                                <div id="notificationsList" class="divide-y divide-gray-200">
                                    <!-- Notifications will be loaded here -->
                                    <div class="p-8 text-center text-gray-500">
                                        <i class="fas fa-spinner fa-spin text-2xl mb-2"></i>
                                        <p>Loading notifications...</p>
                                    </div>
                                </div>

                                <!-- Footer -->
                                <div class="p-3 border-t border-gray-200 bg-gray-50 text-center">
                                    <a href="notifications_cont_dev.php" class="text-sm text-navy hover:text-gold font-semibold">
                                        View all notifications
                                    </a>
                                </div>
                            </div>
                        </div>

                        <div class="hidden md:block">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-purple rounded-full flex items-center justify-center mr-2">
                                    <span class="text-white font-bold text-sm"><?php echo htmlspecialchars($initials); ?></span>
                                </div>
                                <span class="text-navy"><?php echo htmlspecialchars(explode(' ', $display_name)[0]); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <main class="container mx-auto px-6 py-8">
            <?php if ($flash): ?>
            <div class="mb-6 p-4 rounded-lg <?php echo $flash['type'] === 'error' ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'; ?>">
                <?php echo htmlspecialchars($flash['text']); ?>
            </div>
            <?php endif; ?>

            <!-- Filters -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
                <form method="GET" class="flex flex-col md:flex-row md:items-center md:justify-between space-y-4 md:space-y-0">
                    <div class="flex flex-col sm:flex-row space-y-2 sm:space-y-0 sm:space-x-4">
                        <select name="course_id" class="px-4 py-2 border border-gray-300 rounded-lg">
                            <option value="">All Courses</option>
                            <?php foreach ($all_courses as $courseItem): ?>
                            <option value="<?php echo $courseItem['id']; ?>" <?php echo (isset($_GET['course_id']) && $_GET['course_id'] == $courseItem['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($courseItem['course_name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        
                        <select name="is_active" class="px-4 py-2 border border-gray-300 rounded-lg">
                            <option value="">All Status</option>
                            <option value="1" <?php echo (isset($_GET['is_active']) && $_GET['is_active'] == '1') ? 'selected' : ''; ?>>Active</option>
                            <option value="0" <?php echo (isset($_GET['is_active']) && $_GET['is_active'] == '0') ? 'selected' : ''; ?>>Inactive</option>
                        </select>

                        <button type="submit" class="bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition">
                            <i class="fas fa-filter mr-1"></i>Filter
                        </button>
                    </div>
                    
                    <div class="relative">
                        <input type="text" name="search" value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>" placeholder="Search exams..." class="pl-10 pr-4 py-2 border border-gray-300 rounded-lg">
                        <i class="fas fa-search absolute left-3 top-3 text-gray-400"></i>
                    </div>
                </form>
            </div>

            <!-- Stats Cards -->
            <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-file-alt text-blue-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $total_exams; ?></h3>
                    <p class="text-gray-600">Total Exams</p>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-check-circle text-green-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $active_exams; ?></h3>
                    <p class="text-gray-600">Active</p>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-yellow-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-pause-circle text-yellow-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $inactive_exams; ?></h3>
                    <p class="text-gray-600">Inactive</p>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-purple-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-users text-purple-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $total_attempts; ?></h3>
                    <p class="text-gray-600">Total Attempts</p>
                </div>
            </div>

            <!-- Exams List -->
            <div class="space-y-6">
                <?php if (empty($mock_exams)): ?>
                <div class="bg-white rounded-xl shadow-lg p-12 text-center">
                    <div class="text-gray-400 mb-4"><i class="fas fa-file-alt text-6xl"></i></div>
                    <h3 class="text-xl font-semibold text-gray-600 mb-2">No Mock Exams Found</h3>
                    <p class="text-gray-500 mb-4">
                        <?php if (!empty($filters)): ?>
                        No exams match your filters.
                        <?php else: ?>
                        Create your first mock exam to help students prepare.
                        <?php endif; ?>
                    </p>
                    <button onclick="openCreateModal()" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-plus mr-2"></i>Create Your First Exam
                    </button>
                </div>
                <?php else: ?>
                <?php foreach ($mock_exams as $exam): 
                    $deadlineStatus = getMarkingDeadlineStatus($exam['marking_deadline'] ?? null, $exam['marking_type']);
                ?>
                <div class="bg-white rounded-xl shadow-lg p-6 exam-card">
                    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between">
                        <div class="flex-1">
                            <div class="flex items-start justify-between mb-3">
                                <div>
                                    <h3 class="text-xl font-bold text-navy mb-1"><?php echo htmlspecialchars($exam['title']); ?></h3>
                                    <p class="text-sm text-gray-600 mb-2"><?php echo htmlspecialchars($exam['course_name'] ?? 'No Course'); ?></p>
                                    <p class="text-gray-700"><?php echo htmlspecialchars($exam['description']); ?></p>
                                </div>
                                <div class="flex flex-col gap-2 ml-4">
                                    <span class="px-3 py-1 text-xs rounded-full <?php echo $exam['is_active'] ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-800'; ?>">
                                        <?php echo $exam['is_active'] ? 'Active' : 'Inactive'; ?>
                                    </span>
                                    <?php if ($deadlineStatus): ?>
                                    <span class="px-3 py-1 text-xs rounded-full <?php echo $deadlineStatus['class']; ?>">
                                        <i class="fas fa-<?php echo $deadlineStatus['icon']; ?> mr-1"></i>
                                        <?php echo $deadlineStatus['text']; ?>
                                    </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <div class="grid grid-cols-2 md:grid-cols-<?php echo ($exam['marking_type'] === 'teacher' && !empty($exam['marking_deadline'])) ? '5' : '4'; ?> gap-4 mb-4">
                                <div>
                                    <div class="text-sm text-gray-500">Duration</div>
                                    <div class="font-semibold text-navy"><?php echo $exam['duration']; ?> min</div>
                                </div>
                                <div>
                                    <div class="text-sm text-gray-500">Questions</div>
                                    <div class="font-semibold text-navy"><?php echo $exam['question_count']; ?></div>
                                </div>
                                <div>
                                    <div class="text-sm text-gray-500">Marking</div>
                                    <div class="font-semibold text-navy"><?php echo ucfirst($exam['marking_type']); ?></div>
                                </div>
                                <div>
                                    <div class="text-sm text-gray-500">Attempts</div>
                                    <div class="font-semibold text-navy"><?php echo $exam['attempt_count']; ?></div>
                                </div>
                                <?php if ($exam['marking_type'] === 'teacher' && !empty($exam['marking_deadline'])): ?>
                                <div>
                                    <div class="text-sm text-gray-500">Mark By</div>
                                    <div class="font-semibold text-navy text-xs">
                                        <?php echo date('M j, g:i A', strtotime($exam['marking_deadline'])); ?>
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>
                            
                            <div class="text-xs text-gray-500">
                                Created: <?php echo date('M d, Y', strtotime($exam['created_at'])); ?>
                            </div>
                        </div>
                        
                        <div class="mt-4 lg:mt-0 lg:ml-6 flex flex-col space-y-2">
                            <button onclick="window.location.href='preview_mock_exam_cont_dev.php?id=<?php echo $exam['id']; ?>'" class="bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition text-sm">
    <i class="fas fa-eye mr-1"></i> View
</button>
                            <button onclick="editExam(<?php echo $exam['id']; ?>)" class="bg-gray-100 text-gray-700 px-4 py-2 rounded-lg hover:bg-gray-200 transition text-sm">
                                <i class="fas fa-edit mr-1"></i> Edit
                            </button>
                            <button onclick="deleteExam(<?php echo $exam['id']; ?>)" class="bg-red-100 text-red-700 px-4 py-2 rounded-lg hover:bg-red-200 transition text-sm">
                                <i class="fas fa-trash mr-1"></i> Delete
                            </button>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <!-- Create Exam Modal -->
    <div id="createModal" class="fixed inset-0 bg-black bg-opacity-50 hidden flex items-center justify-center z-50">
        <div class="bg-white rounded-xl p-6 w-full max-w-2xl mx-4 max-h-screen overflow-y-auto">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-xl font-bold text-navy">Create Mock Exam</h2>
                <button onclick="closeCreateModal()" class="text-gray-400 hover:text-gray-600"><i class="fas fa-times"></i></button>
            </div>
            
            <form method="POST" class="space-y-4">
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="questions_json" id="questions_json" value="[]">
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Course *</label>
                    <select name="course_id" class="w-full p-2 border border-gray-300 rounded-lg" required>
                        <option value="">Select a Course</option>
                        <?php foreach ($all_courses as $courseItem): ?>
                        <option value="<?php echo $courseItem['id']; ?>"><?php echo htmlspecialchars($courseItem['course_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Exam Title *</label>
                    <input type="text" name="title" class="w-full p-2 border border-gray-300 rounded-lg" placeholder="e.g., Mathematics Term 1 Mock Exam" required>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Description</label>
                    <textarea name="description" rows="3" class="w-full p-2 border border-gray-300 rounded-lg" placeholder="Describe the exam..."></textarea>
                </div>
                
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Duration (minutes) *</label>
                        <input type="number" name="duration" class="w-full p-2 border border-gray-300 rounded-lg" value="120" required>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Marking Type</label>
                        <select name="marking_type" id="create_marking_type" class="w-full p-2 border border-gray-300 rounded-lg" onchange="toggleCreateMarkingDeadline()">
                            <option value="auto">Auto</option>
                            <option value="teacher">Teacher</option>
                        </select>
                    </div>
                </div>
                
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Start Date</label>
                        <input type="date" name="start_date" id="create_start_date" class="w-full p-2 border border-gray-300 rounded-lg" value="<?php echo date('Y-m-d'); ?>">
                    </div>
                    <div id="create_marking_deadline_container" style="display: none;">
                        <label class="block text-sm font-medium text-gray-700 mb-1">
                            Marking Deadline 
                            <i class="fas fa-info-circle text-gray-400" title="Deadline for teachers to complete marking"></i>
                        </label>
                        <input type="datetime-local" name="marking_deadline" id="create_marking_deadline" class="w-full p-2 border border-gray-300 rounded-lg">
                    </div>
                </div>
                
                <div class="flex items-center">
                    <label class="flex items-center">
                        <input type="checkbox" name="is_active" value="1" checked class="mr-2">
                        <span class="text-sm font-medium text-gray-700">Active</span>
                    </label>
                </div>
                
                <div class="question-builder">
                    <div class="flex justify-between items-center mb-3">
                        <h3 class="font-semibold text-navy">Questions</h3>
                        <button type="button" onclick="addQuestion()" class="bg-blue-100 text-blue-700 px-3 py-1 rounded text-sm">
                            <i class="fas fa-plus mr-1"></i>Add Question
                        </button>
                    </div>
                    <div id="questions-container">
                        <p class="text-gray-500 text-sm text-center py-4">Click "Add Question" to start building your exam</p>
                    </div>
                </div>
                
                <div class="flex space-x-2 pt-4">
                    <button type="button" onclick="closeCreateModal()" class="flex-1 bg-gray-200 text-gray-700 py-2 px-4 rounded-lg hover:bg-gray-300 transition">Cancel</button>
                    <button type="submit" class="flex-1 bg-purple text-white py-2 px-4 rounded-lg hover:bg-indigo-700 transition">Create Exam</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const menuButton = document.getElementById('menuButton');
        const sidebar = document.querySelector('.sidebar');
        const overlay = document.getElementById('overlay');
        
        if (menuButton && sidebar && overlay) {
            menuButton.addEventListener('click', () => {
                sidebar.classList.add('active');
                overlay.classList.add('active');
            });
            
            document.getElementById('closeSidebar').addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
            
            overlay.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
        }

        const exams = <?php echo json_encode($mock_exams); ?>;
        let questions = [];

        function toggleCreateMarkingDeadline() {
            const markingType = document.getElementById('create_marking_type').value;
            const deadlineContainer = document.getElementById('create_marking_deadline_container');
            const deadlineInput = document.getElementById('create_marking_deadline');
            
            if (markingType === 'teacher') {
                deadlineContainer.style.display = 'block';
                // Set default deadline to 7 days from start date
                const startDateInput = document.getElementById('create_start_date');
                if (startDateInput && startDateInput.value) {
                    const startDate = new Date(startDateInput.value);
                    startDate.setDate(startDate.getDate() + 7);
                    startDate.setHours(23, 59);
                    deadlineInput.value = startDate.toISOString().slice(0, 16);
                }
            } else {
                deadlineContainer.style.display = 'none';
                deadlineInput.value = '';
            }
        }

        function openCreateModal() {
            questions = [];
            updateQuestionsJSON();
            document.getElementById('createModal').classList.remove('hidden');
            toggleCreateMarkingDeadline();
        }

        function closeCreateModal() {
            document.getElementById('createModal').classList.add('hidden');
        }

        function addQuestion() {
            const questionId = Date.now();
            questions.push({
                id: questionId,
                type: 'mcq',
                question: '',
                options: ['', '', '', ''],
                correct_answer: 0
            });
            renderQuestions();
            updateQuestionsJSON();
        }

        function renderQuestions() {
            const container = document.getElementById('questions-container');
            if (questions.length === 0) {
                container.innerHTML = '<p class="text-gray-500 text-sm text-center py-4">Click "Add Question" to start</p>';
                return;
            }
            
            container.innerHTML = questions.map((q, index) => `
                <div class="border border-gray-200 rounded-lg p-3 mb-3">
                    <div class="flex justify-between items-center mb-2">
                        <span class="font-medium text-navy">Question ${index + 1}</span>
                        <button type="button" onclick="removeQuestion(${index})" class="text-red-600 hover:text-red-700">
                            <i class="fas fa-trash"></i>
                        </button>
                    </div>
                    <input type="text" placeholder="Question text" 
                           onchange="updateQuestion(${index}, 'question', this.value)"
                           value="${q.question}" 
                           class="w-full p-2 border border-gray-300 rounded mb-2">
                    ${q.options.map((opt, i) => `
                        <div class="flex items-center mb-2">
                            <input type="radio" name="correct_${index}" ${q.correct_answer === i ? 'checked' : ''} 
                                   onchange="updateQuestion(${index}, 'correct_answer', ${i})" class="mr-2">
                            <input type="text" placeholder="Option ${i + 1}" 
                                   onchange="updateQuestionOption(${index}, ${i}, this.value)"
                                   value="${opt}" 
                                   class="flex-1 p-2 border border-gray-300 rounded">
                        </div>
                    `).join('')}
                </div>
            `).join('');
        }

        function updateQuestion(index, field, value) {
            questions[index][field] = value;
            updateQuestionsJSON();
        }

        function updateQuestionOption(index, optIndex, value) {
            questions[index].options[optIndex] = value;
            updateQuestionsJSON();
        }

        function removeQuestion(index) {
            questions.splice(index, 1);
            renderQuestions();
            updateQuestionsJSON();
        }

        function updateQuestionsJSON() {
            document.getElementById('questions_json').value = JSON.stringify(questions);
        }

        function viewExam(examId) {
            const exam = exams.find(e => e.id == examId);
            if (exam) {
                alert(`Exam: ${exam.title}\nDuration: ${exam.duration} min\nQuestions: ${exam.question_count}\nStatus: ${exam.is_active ? 'Active' : 'Inactive'}`);
            }
        }

        function editExam(examId) {
            // Redirect to dedicated editor page
            window.location.href = 'edit_mock_exam.php?id=' + examId;
        }

        function deleteExam(examId) {
            const exam = exams.find(e => e.id == examId);
            if (exam && confirm(`Delete "${exam.title}"?`)) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.innerHTML = `
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="exam_id" value="${examId}">
                `;
                document.body.appendChild(form);
                form.submit();
            }
        }

        // Notification Widget JavaScript
        let currentFilter = 'all';
        let notificationCheckInterval;

        // Toggle notification dropdown
        function toggleNotifications() {
            const dropdown = document.getElementById('notificationDropdown');
            dropdown.classList.toggle('active');
            
            if (dropdown.classList.contains('active')) {
                loadNotifications();
            }
        }

        // Close dropdown when clicking outside
        document.addEventListener('click', function(event) {
            const widget = document.getElementById('notificationWidget');
            if (widget && !widget.contains(event.target)) {
                document.getElementById('notificationDropdown').classList.remove('active');
            }
        });

        // Load notifications via AJAX
        function loadNotifications() {
            fetch(`api/get_notifications.php?filter=${currentFilter}&limit=10`)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        displayNotifications(data.notifications);
                        updateNotificationBadge(data.unread_count);
                    }
                })
                .catch(error => {
                    console.error('Error loading notifications:', error);
                    document.getElementById('notificationsList').innerHTML = `
                        <div class="p-8 text-center text-red-500">
                            <i class="fas fa-exclamation-circle text-2xl mb-2"></i>
                            <p>Failed to load notifications</p>
                        </div>
                    `;
                });
        }

        // Display notifications in the list
        function displayNotifications(notifications) {
            const listElement = document.getElementById('notificationsList');
            
            if (notifications.length === 0) {
                listElement.innerHTML = `
                    <div class="p-8 text-center text-gray-500">
                        <i class="fas fa-inbox text-4xl mb-3 text-gray-400"></i>
                        <p>No notifications</p>
                    </div>
                `;
                return;
            }
            
            listElement.innerHTML = notifications.map(notification => {
                const icon = getNotificationIcon(notification.type);
                const timeAgo = formatTimeAgo(notification.created_at);
                const unreadClass = notification.is_read ? '' : 'unread';
                
                return `
                    <div class="notification-item ${unreadClass}" onclick="handleNotificationClick(${notification.notification_id}, ${notification.is_read})">
                        <div class="flex items-start space-x-3">
                            <div class="notification-icon ${icon.bgColor}">
                                <i class="fas ${icon.icon} ${icon.textColor}"></i>
                            </div>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm ${notification.is_read ? 'text-gray-600' : 'text-navy font-semibold'}">
                                    ${escapeHtml(notification.message)}
                                </p>
                                <p class="text-xs text-gray-500 mt-1">
                                    <i class="far fa-clock mr-1"></i>${timeAgo}
                                </p>
                            </div>
                            ${!notification.is_read ? '<div class="flex-shrink-0"><div class="w-2 h-2 bg-gold rounded-full"></div></div>' : ''}
                        </div>
                    </div>
                `;
            }).join('');
        }

        // Get icon based on notification type
        function getNotificationIcon(type) {
            const icons = {
                content_upload: { icon: 'fa-upload', bgColor: 'bg-blue-100', textColor: 'text-blue-600' },
                content_update: { icon: 'fa-sync', bgColor: 'bg-green-100', textColor: 'text-green-600' },
                content_edit: { icon: 'fa-edit', bgColor: 'bg-yellow-100', textColor: 'text-yellow-600' },
                content_delete: { icon: 'fa-trash', bgColor: 'bg-red-100', textColor: 'text-red-600' },
                upload: { icon: 'fa-upload', bgColor: 'bg-blue-100', textColor: 'text-blue-600' },
                edit: { icon: 'fa-edit', bgColor: 'bg-yellow-100', textColor: 'text-yellow-600' },
                delete: { icon: 'fa-trash', bgColor: 'bg-red-100', textColor: 'text-red-600' },
                add: { icon: 'fa-plus-circle', bgColor: 'bg-green-100', textColor: 'text-green-600' },
                approval: { icon: 'fa-check-circle', bgColor: 'bg-green-100', textColor: 'text-green-600' },
                student_activity: { icon: 'fa-users', bgColor: 'bg-indigo-100', textColor: 'text-indigo-600' }
            };
            return icons[type] || { icon: 'fa-bell', bgColor: 'bg-gray-100', textColor: 'text-gray-600' };
        }

        // Format timestamp to relative time
        function formatTimeAgo(timestamp) {
            const now = new Date();
            const time = new Date(timestamp);
            const diff = Math.floor((now - time) / 1000);
            
            if (diff < 60) return 'Just now';
            if (diff < 3600) return `${Math.floor(diff / 60)} min ago`;
            if (diff < 86400) return `${Math.floor(diff / 3600)} hours ago`;
            if (diff < 604800) return `${Math.floor(diff / 86400)} days ago`;
            
            return time.toLocaleDateString();
        }

        // Escape HTML to prevent XSS
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        // Handle notification click
        function handleNotificationClick(notificationId, isRead) {
            if (!isRead) {
                markAsRead(notificationId);
            }
        }

        // Mark single notification as read
        function markAsRead(notificationId) {
            fetch('api/mark_notification_read.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ notification_id: notificationId })
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    loadNotifications();
                    updateNotificationCount();
                }
            })
            .catch(error => console.error('Error:', error));
        }

        // Mark all as read
        function markAllAsRead() {
            fetch('api/mark_all_notifications_read.php', {
                method: 'POST'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    loadNotifications();
                    updateNotificationCount();
                }
            })
            .catch(error => console.error('Error:', error));
        }

        // Filter notifications
        function filterNotifications(filter) {
            currentFilter = filter;
            
            document.querySelectorAll('.filter-tab').forEach(tab => {
                tab.classList.remove('active');
                if (tab.dataset.filter === filter) {
                    tab.classList.add('active');
                }
            });
            
            loadNotifications();
        }

        // Update notification badge
        function updateNotificationBadge(count) {
            const badge = document.getElementById('notificationBadge');
            if (badge) {
                if (count > 0) {
                    badge.textContent = count > 99 ? '99+' : count;
                    badge.style.display = 'block';
                } else {
                    badge.style.display = 'none';
                }
            }
        }

        // Update notification count
        function updateNotificationCount() {
            fetch('api/get_notification_count.php')
                .then(response => response.json())
                .then(data => {
                    updateNotificationBadge(data.count);
                })
                .catch(error => console.error('Error:', error));
        }

        // Auto-refresh notification count every 30 seconds
        function startNotificationChecking() {
            updateNotificationCount();
            notificationCheckInterval = setInterval(updateNotificationCount, 30000);
        }

        // Stop checking
        function stopNotificationChecking() {
            if (notificationCheckInterval) {
                clearInterval(notificationCheckInterval);
            }
        }

        // Start checking when page loads
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', startNotificationChecking);
        } else {
            startNotificationChecking();
        }

        // Stop checking when page unloads
        window.addEventListener('beforeunload', stopNotificationChecking);
    </script>
</body>
</html>