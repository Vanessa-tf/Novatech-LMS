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

// Get course_id from URL
$course_id = isset($_GET['course_id']) ? (int)$_GET['course_id'] : 0;

if ($course_id <= 0) {
    $_SESSION['error'] = "Invalid course selected.";
    header("Location: my-subjects.php");
    exit;
}

// Fetch teacher info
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

// Fetch course details
try {
    $stmt = $pdo->prepare("SELECT id, course_name FROM courses WHERE id = ?");
    $stmt->execute([$course_id]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$course) {
        $_SESSION['error'] = "Course not found.";
        header("Location: my-subjects.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching course: " . $e->getMessage());
    header("Location: my-subjects.php");
    exit;
}

// Fetch course content (lessons, videos, PDFs, quizzes)
try {
    $stmt = $pdo->prepare("
        SELECT id, content_type, title, description, url, order_index 
        FROM course_content 
        WHERE course_id = ? 
        ORDER BY order_index ASC
    ");
    $stmt->execute([$course_id]);
    $course_content = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching course content: " . $e->getMessage());
    $course_content = [];
}

// Fetch study materials uploaded by content developers (for teachers or both)
try {
    $stmt = $pdo->prepare("
        SELECT 
            sm.id,
            sm.title,
            sm.description,
            sm.category,
            sm.file_name,
            sm.file_type,
            sm.file_size,
            sm.download_count,
            sm.view_count,
            sm.target_audience,
            sm.created_at,
            sm.updated_at
        FROM study_materials sm
        WHERE sm.course_id = ? 
        AND sm.status = 'published'
        AND (sm.target_audience = 'teachers' OR sm.target_audience = 'both')
        ORDER BY sm.created_at DESC
    ");
    $stmt->execute([$course_id]);
    $study_materials = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Format file sizes
    foreach ($study_materials as &$material) {
        $bytes = $material['file_size'];
        if ($bytes >= 1048576) {
            $material['formatted_file_size'] = round($bytes / 1048576, 1) . ' MB';
        } elseif ($bytes >= 1024) {
            $material['formatted_file_size'] = round($bytes / 1024, 1) . ' KB';
        } else {
            $material['formatted_file_size'] = $bytes . ' B';
        }
    }
    unset($material);
    
} catch (PDOException $e) {
    error_log("Error fetching study materials: " . $e->getMessage());
    $study_materials = [];
}

// Count students enrolled in this course
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT student_id) as student_count
        FROM student_teacher_assignments
        WHERE teacher_id = ? AND course_id = ?
    ");
    $stmt->execute([$teacher_id, $course_id]);
    $enrollment_data = $stmt->fetch(PDO::FETCH_ASSOC);
    $student_count = $enrollment_data['student_count'] ?? 0;
} catch (PDOException $e) {
    error_log("Error counting students: " . $e->getMessage());
    $student_count = 0;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($course['course_name']); ?> - Course Content - NovaTech FET College</title>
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
        .content-item { transition: all 0.3s ease; }
        .content-item:hover { transform: translateX(4px); box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1); }
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .notification-dot { position: absolute; top: -5px; right: -5px; width: 12px; height: 12px; background-color: #ef4444; border-radius: 50%; }
        .section-header { border-left: 4px solid var(--gold); padding-left: 16px; margin: 24px 0 16px 0; }
        
        /* Download notification animation */
        @keyframes slideIn {
            from {
                transform: translateX(400px);
                opacity: 0;
            }
            to {
                transform: translateX(0);
                opacity: 1;
            }
        }
        .download-notification {
            animation: slideIn 0.3s ease-out;
            transition: all 0.3s ease;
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
                <a href="my-students.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-users mr-3"></i><span>My Students</span>
                </a>
                <a href="my-subjects.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white border-b-2 border-gold">
                    <i class="fas fa-book mr-3"></i><span>My Subjects</span>
                </a>
                <a href="teacher-schedule.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-calendar-alt mr-3"></i><span>Timetable</span>
                </a>
                <a href="teacher-live-lessons.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-video mr-3"></i><span>Live Lessons</span>
                </a>
                <a href="assignments.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-check-square mr-3"></i><span>Assignments</span>
                </a>
                <a href="tutor-requests.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-chalkboard-teacher mr-3"></i><span>Tutor Requests</span>
                </a>
                <a href="teacher-messages.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-envelope mr-3"></i><span>Messages</span>
                </a>
                <a href="teacher-settings.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
                    <i class="fas fa-cog mr-3"></i><span>Settings</span>
                </a>
                <a href="logout.php" class="flex items-center p-3 rounded-lg hover:bg-white hover:bg-opacity-10 transition text-white">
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
                    <h1 class="text-xl font-bold text-navy"><?php echo htmlspecialchars($course['course_name']); ?> - Course Content</h1>
                    <div class="flex items-center space-x-4">
                        <div class="relative">
                            <button id="notificationButton" class="text-navy relative">
                                <i class="fas fa-bell"></i>
                                <span id="notificationDot" class="notification-dot hidden"></span>
                            </button>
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

        <!-- Course Content -->
        <main class="container mx-auto px-6 py-8">
            <!-- Course Overview Card -->
            <div class="bg-gradient-to-r from-blue-600 to-blue-800 rounded-xl shadow-lg p-6 mb-6 text-white">
                <div class="flex justify-between items-center">
                    <div>
                        <h2 class="text-2xl font-bold mb-2"><?php echo htmlspecialchars($course['course_name']); ?></h2>
                        <p class="opacity-90">Manage course content and resources for your students</p>
                    </div>
                    <div class="text-center">
                        <div class="text-3xl font-bold"><?php echo $student_count; ?></div>
                        <div class="text-sm opacity-90">Students Enrolled</div>
                    </div>
                </div>
            </div>

            <!-- Stats Cards -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
                <div class="bg-white rounded-xl shadow-lg p-6">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mr-4">
                            <i class="fas fa-book-open text-purple-600 text-xl"></i>
                        </div>
                        <div>
                            <div class="text-2xl font-bold text-navy"><?php echo count($course_content); ?></div>
                            <div class="text-gray-600 text-sm">Course Lessons</div>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mr-4">
                            <i class="fas fa-folder-open text-green-600 text-xl"></i>
                        </div>
                        <div>
                            <div class="text-2xl font-bold text-navy"><?php echo count($study_materials); ?></div>
                            <div class="text-gray-600 text-sm">Study Materials</div>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6">
                    <div class="flex items-center">
                        <div class="w-12 h-12 bg-orange-100 rounded-lg flex items-center justify-center mr-4">
                            <i class="fas fa-download text-orange-600 text-xl"></i>
                        </div>
                        <div>
                            <div class="text-2xl font-bold text-navy"><?php echo array_sum(array_column($study_materials, 'download_count')); ?></div>
                            <div class="text-gray-600 text-sm">Total Downloads</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-bold text-navy">Course Materials & Resources</h2>
                    <a href="my-subjects.php" class="text-gold hover:underline flex items-center">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Subjects
                    </a>
                </div>

                <?php if (empty($course_content) && empty($study_materials)): ?>
                    <div class="text-center py-12 text-gray-500">
                        <i class="fas fa-folder-open text-6xl mb-4 opacity-50"></i>
                        <p class="text-lg mb-2">No content available for this course yet.</p>
                        <p class="text-sm">Content developers are working on adding materials. Check back soon!</p>
                    </div>
                <?php else: ?>
                    
                    <!-- Course Lessons & Content -->
                    <?php if (!empty($course_content)): ?>
                    <div class="section-header">
                        <h3 class="text-lg font-bold text-navy">Course Lessons & Activities</h3>
                    </div>
                    <div class="space-y-4 mb-8">
                        <?php foreach ($course_content as $item): ?>
                            <?php
                            // Determine icon, color, and link based on content type
                            $icon = 'fa-file-alt';
                            $bg_color = 'bg-gray-100';
                            $text_color = 'text-gray-600';
                            $type_label = 'Content';
                            $link = '';
                            $target = '';
                            
                            switch ($item['content_type']) {
                                case 'video':
                                    $icon = 'fa-video';
                                    $bg_color = 'bg-red-100';
                                    $text_color = 'text-red-600';
                                    $type_label = 'Video';
                                    $link = !empty($item['url']) ? htmlspecialchars($item['url']) : '';
                                    $target = 'target="_blank"';
                                    break;
                                case 'pdf':
                                    $icon = 'fa-file-pdf';
                                    $bg_color = 'bg-orange-100';
                                    $text_color = 'text-orange-600';
                                    $type_label = 'PDF';
                                    $link = !empty($item['url']) ? htmlspecialchars($item['url']) : '';
                                    $target = 'target="_blank"';
                                    break;
                                case 'quiz':
                                    $icon = 'fa-question-circle';
                                    $bg_color = 'bg-purple-100';
                                    $text_color = 'text-purple-600';
                                    $type_label = 'Quiz';
                                    $link = 'view_quiz_submissions.php?quiz_id=' . $item['id'];
                                    $target = '';
                                    break;
                                case 'lesson':
                                    $icon = 'fa-book-open';
                                    $bg_color = 'bg-blue-100';
                                    $text_color = 'text-blue-600';
                                    $type_label = 'Lesson';
                                    $link = !empty($item['url']) ? htmlspecialchars($item['url']) : '';
                                    $target = 'target="_blank"';
                                    break;
                            }
                            ?>
                            
                            <div class="content-item flex justify-between items-center p-4 border border-gray-200 rounded-lg hover:border-gold transition">
                                <div class="flex items-center flex-1">
                                    <div class="w-12 h-12 <?php echo $bg_color; ?> rounded-lg flex items-center justify-center mr-4">
                                        <i class="fas <?php echo $icon; ?> <?php echo $text_color; ?> text-xl"></i>
                                    </div>
                                    <div class="flex-1">
                                        <h3 class="font-semibold text-navy text-lg"><?php echo htmlspecialchars($item['title']); ?></h3>
                                        <?php if (!empty($item['description'])): ?>
                                        <p class="text-sm text-gray-600 mt-1"><?php echo htmlspecialchars(substr($item['description'], 0, 120)); ?><?php echo strlen($item['description']) > 120 ? '...' : ''; ?></p>
                                        <?php endif; ?>
                                        <span class="inline-block mt-2 text-xs bg-gray-100 text-gray-600 px-2 py-1 rounded">
                                            <?php echo $type_label; ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="ml-4">
                                    <?php if (!empty($link)): ?>
                                        <?php if ($item['content_type'] === 'quiz'): ?>
                                        <a href="<?php echo $link; ?>" class="bg-purple-600 text-white px-6 py-2 rounded-lg hover:bg-purple-700 transition inline-flex items-center">
                                            <i class="fas fa-chart-bar mr-2"></i>View Results
                                        </a>
                                        <?php else: ?>
                                        <a href="<?php echo $link; ?>" <?php echo $target; ?> class="bg-navy text-white px-6 py-2 rounded-lg hover:bg-opacity-90 transition inline-flex items-center">
                                            <i class="fas fa-external-link-alt mr-2"></i>View
                                        </a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-gray-400 text-sm italic">Not available</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Study Materials Section -->
                    <?php if (!empty($study_materials)): ?>
                    <div class="section-header">
                        <h3 class="text-lg font-bold text-navy">Teaching Resources & Materials</h3>
                        <p class="text-sm text-gray-600 mt-1">Materials uploaded by Content Developers for teachers</p>
                    </div>
                    <div class="space-y-4">
                        <?php foreach ($study_materials as $material): ?>
                            <?php
                            // Determine icon and color based on file type
                            $fileExt = strtolower($material['file_type']);
                            $icon = 'fa-file';
                            $bg_color = 'bg-gray-100';
                            $text_color = 'text-gray-600';
                            
                            switch ($fileExt) {
                                case 'pdf':
                                    $icon = 'fa-file-pdf';
                                    $bg_color = 'bg-red-100';
                                    $text_color = 'text-red-600';
                                    break;
                                case 'doc':
                                case 'docx':
                                    $icon = 'fa-file-word';
                                    $bg_color = 'bg-blue-100';
                                    $text_color = 'text-blue-600';
                                    break;
                                case 'ppt':
                                case 'pptx':
                                    $icon = 'fa-file-powerpoint';
                                    $bg_color = 'bg-orange-100';
                                    $text_color = 'text-orange-600';
                                    break;
                                case 'xls':
                                case 'xlsx':
                                    $icon = 'fa-file-excel';
                                    $bg_color = 'bg-green-100';
                                    $text_color = 'text-green-600';
                                    break;
                                case 'txt':
                                    $icon = 'fa-file-alt';
                                    $bg_color = 'bg-gray-100';
                                    $text_color = 'text-gray-600';
                                    break;
                                case 'zip':
                                    $icon = 'fa-file-archive';
                                    $bg_color = 'bg-yellow-100';
                                    $text_color = 'text-yellow-600';
                                    break;
                            }

                            // Category badge
                            $category_display = ucwords(str_replace('_', ' ', $material['category']));
                            
                            // Audience badge
                            $audience = $material['target_audience'];
                            $audience_color = $audience === 'teachers' ? 'bg-orange-100 text-orange-700' : 'bg-teal-100 text-teal-700';
                            $audience_icon = $audience === 'teachers' ? 'fa-chalkboard-teacher' : 'fa-users';
                            ?>
                            
                            <div class="content-item flex justify-between items-center p-4 border border-gray-200 rounded-lg hover:border-gold transition">
                                <div class="flex items-center flex-1">
                                    <div class="w-12 h-12 <?php echo $bg_color; ?> rounded-lg flex items-center justify-center mr-4">
                                        <i class="fas <?php echo $icon; ?> <?php echo $text_color; ?> text-xl"></i>
                                    </div>
                                    <div class="flex-1">
                                        <div class="flex items-center gap-2 mb-1">
                                            <h3 class="font-semibold text-navy text-lg material-title"><?php echo htmlspecialchars($material['title']); ?></h3>
                                            <?php if (strtotime($material['created_at']) > strtotime('-7 days')): ?>
                                            <span class="text-xs bg-green-100 text-green-700 px-2 py-1 rounded">New</span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($material['description'])): ?>
                                        <p class="text-sm text-gray-600 mt-1"><?php echo htmlspecialchars(substr($material['description'], 0, 120)); ?><?php echo strlen($material['description']) > 120 ? '...' : ''; ?></p>
                                        <?php endif; ?>
                                        <div class="flex items-center gap-3 mt-2 flex-wrap">
                                            <span class="inline-block text-xs bg-purple-100 text-purple-700 px-2 py-1 rounded">
                                                <?php echo $category_display; ?>
                                            </span>
                                            <span class="inline-block text-xs <?php echo $audience_color; ?> px-2 py-1 rounded">
                                                <i class="fas <?php echo $audience_icon; ?> mr-1"></i><?php echo ucfirst($audience); ?>
                                            </span>
                                            <span class="text-xs text-gray-500">
                                                <i class="fas fa-download mr-1"></i><?php echo $material['download_count']; ?> downloads
                                            </span>
                                            <span class="text-xs text-gray-500">
                                                <i class="fas fa-file mr-1"></i><?php echo $material['formatted_file_size']; ?>
                                            </span>
                                            <span class="text-xs text-gray-500">
                                                <i class="fas fa-clock mr-1"></i><?php echo date('M d, Y', strtotime($material['created_at'])); ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <div class="ml-4">
                                    <a href="download_study_material.php?id=<?php echo $material['id']; ?>" class="download-btn bg-gold text-navy px-6 py-2 rounded-lg hover:bg-yellow-500 transition inline-flex items-center font-semibold">
                                        <i class="fas fa-download mr-2"></i>Download
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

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

        // Download notification system
        function showDownloadNotification(fileName) {
            const notification = document.createElement('div');
            notification.className = 'download-notification fixed top-20 right-6 bg-green-500 text-white px-6 py-4 rounded-lg shadow-lg z-50 flex items-center space-x-3';
            notification.style.minWidth = '320px';
            notification.innerHTML = `
                <div class="flex items-center justify-center w-10 h-10 bg-white bg-opacity-20 rounded-full">
                    <i class="fas fa-check-circle text-2xl"></i>
                </div>
                <div class="flex-1">
                    <p class="font-semibold text-lg">Download Started!</p>
                    <p class="text-sm opacity-90 mt-1">${fileName}</p>
                </div>
                <button onclick="this.parentElement.remove()" class="text-white opacity-70 hover:opacity-100">
                    <i class="fas fa-times"></i>
                </button>
            `;
            
            document.body.appendChild(notification);
            
            setTimeout(() => {
                notification.style.opacity = '0';
                notification.style.transform = 'translateX(400px)';
                setTimeout(() => notification.remove(), 300);
            }, 8000);
        }

        // Add click handlers to all download buttons
        document.addEventListener('DOMContentLoaded', function() {
            const downloadButtons = document.querySelectorAll('.download-btn');
            
            downloadButtons.forEach(button => {
                button.addEventListener('click', function(e) {
                    const card = this.closest('.content-item');
                    const titleElement = card.querySelector('.material-title');
                    const title = titleElement ? titleElement.textContent.trim() : 'Study Material';
                    
                    showDownloadNotification(title);
                });
            });
        });
    </script>
</body>
</html>