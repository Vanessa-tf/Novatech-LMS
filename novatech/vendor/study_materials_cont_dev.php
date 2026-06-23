<?php
// study_materials_cont_dev.php - Study Materials Management for Content Developers

// Start session first
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'includes/config.php';
require_once 'models/StudyMaterial.php';
require_once 'models/Course.php';

// Ensure the user is a Content Developer
requireRole('content');

// --- Initialize models ---
$studyMaterial = new StudyMaterial();
$course = new Course();

// --- Handle form submissions ---
$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // Handle material creation/upload
    if (isset($_POST['action']) && $_POST['action'] === 'create' && !empty($_FILES['material_file']['name'])) {
        $materialData = [
            'course_id' => (int)$_POST['course_id'],
            'title' => trim($_POST['title']),
            'description' => trim($_POST['description']),
            'category' => $_POST['category'],
            'status' => $_POST['status'] ?? 'published',
            'target_audience' => $_POST['target_audience'] ?? 'students' // New field
        ];
        
        $result = $studyMaterial->create($materialData, $_FILES['material_file']);
        
        if ($result['success']) {
            $flash = ['text' => 'Study material uploaded successfully!', 'type' => 'success'];
        } else {
            $flash = ['text' => $result['error'], 'type' => 'error'];
        }
    }
    
    // Handle material update
    if (isset($_POST['action']) && $_POST['action'] === 'update') {
        $materialData = [
            'title' => trim($_POST['title']),
            'description' => trim($_POST['description']),
            'category' => $_POST['category'],
            'status' => $_POST['status'],
            'target_audience' => $_POST['target_audience'] ?? 'students' // New field
        ];
        
        $result = $studyMaterial->update($_POST['material_id'], $materialData);
        
        if ($result['success']) {
            $flash = ['text' => 'Study material updated successfully!', 'type' => 'success'];
        } else {
            $flash = ['text' => $result['error'], 'type' => 'error'];
        }
    }
    
    // Handle material deletion
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $result = $studyMaterial->delete($_POST['material_id']);
        
        if ($result['success']) {
            $flash = ['text' => 'Study material deleted successfully!', 'type' => 'success'];
        } else {
            $flash = ['text' => $result['error'], 'type' => 'error'];
        }
    }
}

// --- Handle file download ---
if (isset($_GET['download']) && isset($_GET['id'])) {
    $materialId = (int)$_GET['id'];
    $material = $studyMaterial->getById($materialId);
    
    if ($material && file_exists($material['file_path'])) {
        // Record the download
        $studyMaterial->recordDownload($materialId, $_SESSION['user_id']);
        
        // Determine content type based on file extension
        $fileExt = strtolower(pathinfo($material['file_name'], PATHINFO_EXTENSION));
        $contentTypes = [
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        ];
        
        header('Content-Type: ' . ($contentTypes[$fileExt] ?? 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . $material['file_name'] . '"');
        header('Content-Length: ' . filesize($material['file_path']));
        readfile($material['file_path']);
        exit();
    } else {
        $flash = ['text' => 'File not found', 'type' => 'error'];
    }
}

// --- Get user info ---
if (!isset($_SESSION['user_id']) || !isset($_SESSION['first_name']) || !isset($_SESSION['last_name']) ){
    header('Location: logout.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$display_name = $_SESSION['first_name'] . ' ' . $_SESSION['last_name'];
$initials = strtoupper(substr($_SESSION['first_name'], 0, 1) . substr($_SESSION['last_name'], 0, 1));
//$user_email = $_SESSION['username'];

// --- Get filter parameters ---
$filters = [];
if (!empty($_GET['course_id'])) {
    $filters['course_id'] = (int)$_GET['course_id'];
}
if (!empty($_GET['category'])) {
    $filters['category'] = $_GET['category'];
}
if (!empty($_GET['status'])) {
    $filters['status'] = $_GET['status'];
}
if (!empty($_GET['target_audience'])) {
    $filters['target_audience'] = $_GET['target_audience'];
}
if (!empty($_GET['search'])) {
    $filters['search'] = $_GET['search'];
}

// --- Get data from database ---
$all_courses = $course->getAll();
$study_materials = $studyMaterial->getAll($filters);

// --- Calculate statistics ---
$all_materials = $studyMaterial->getAll();
$total_materials = count($all_materials);

// Count materials for students (includes 'students' and 'both')
$student_materials = count(array_filter($all_materials, function($m) {
    $audience = $m['target_audience'] ?? 'students';
    return $audience === 'students' || $audience === 'both';
}));

// Count materials for teachers (includes 'teachers' and 'both')
$teacher_materials = count(array_filter($all_materials, function($m) {
    $audience = $m['target_audience'] ?? 'students';
    return $audience === 'teachers' || $audience === 'both';
}));

$published_materials = count(array_filter($all_materials, function($m) {
    return $m['status'] === 'published';
}));

// Add formatted file size and file type icon to materials
foreach ($study_materials as &$material) {
    // Format file size
    $bytes = $material['file_size'];
    if ($bytes >= 1048576) {
        $material['formatted_file_size'] = round($bytes / 1048576, 1) . ' MB';
    } elseif ($bytes >= 1024) {
        $material['formatted_file_size'] = round($bytes / 1024, 1) . ' KB';
    } else {
        $material['formatted_file_size'] = $bytes . ' B';
    }
    
    // Determine file type for icon
    $fileExt = strtolower($material['file_type']);
    $material['file_icon'] = match($fileExt) {
        'pdf' => 'fas fa-file-pdf text-red-600',
        'doc', 'docx' => 'fas fa-file-word text-blue-600',
        'ppt', 'pptx' => 'fas fa-file-powerpoint text-orange-600',
        'xls', 'xlsx' => 'fas fa-file-excel text-green-600',
        'txt' => 'fas fa-file-alt text-gray-600',
        default => 'fas fa-file text-gray-600'
    };
    
    // Placeholder rating
    $material['rating'] = round(rand(40, 50) / 10, 1);
}
unset($material);

$total_downloads = array_sum(array_column($study_materials, 'download_count'));

// Available categories
$categories = ['study_guide', 'reference', 'worksheet', 'notes', 'lesson_plan', 'teaching_guide', 'answer_key', 'other'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Study Materials - Content Developer Dashboard - NovaTech FET College</title>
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
        .material-card { 
            transition: transform 0.3s ease, box-shadow 0.3s ease; 
            border-radius: 1rem;
        }
        .material-card:hover { 
            transform: translateY(-2px); 
            box-shadow: 0 8px 16px rgba(0, 0, 0, 0.1); 
        }
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar { 
                position: fixed; 
                left: -300px; 
                z-index: 1000; 
                height: 100vh; 
            }
            .sidebar.active { left: 0; }
            .overlay { 
                display: none; 
                position: fixed; 
                top: 0; 
                left: 0; 
                right: 0; 
                bottom: 0; 
                background-color: rgba(0, 0, 0, 0.5); 
                z-index: 999; 
            }
            .overlay.active { display: block; }
        }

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
                <button class="text-white md:hidden" id="closeSidebar">
                    <i class="fas fa-times"></i>
                </button>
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
                    <li>
                        <a href="content_dashboard.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-tachometer-alt mr-3"></i>
                            <span>Dashboard</span>
                        </a>
                    </li>
                    <li>
                        <a href="course_content_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-book mr-3"></i>
                            <span>Courses</span>
                        </a>
                    </li>
                    <li>
                        <a href="mock_exams_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-file-alt mr-3"></i>
                            <span>Mock Exams</span>
                        </a>
                    </li>
                    <li>
                        <a href="study_materials_cont_dev.php" class="flex items-center p-2 rounded-lg bg-purple text-white">
                            <i class="fas fa-book-open mr-3"></i>
                            <span>Study Materials</span>
                        </a>
                    </li>
                    <li>
                        <a href="past_papers_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-file-pdf mr-3"></i>
                            <span>Past Papers</span>
                        </a>
                    </li>
                    
                    <li>
                        <a href="settings_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-cog mr-3"></i>
                            <span>Settings</span>
                        </a>
                    </li>
                    <li>
                        <a href="logout.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-sign-out-alt mr-3"></i>
                            <span>Logout</span>
                        </a>
                    </li>
                </ul>
            </nav>
        </div>
    </div>

    <!-- Main Content -->
    <div class="md:ml-64">
        <!-- Header -->
        <header class="bg-white shadow-md">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton">
                        <i class="fas fa-bars"></i>
                    </button>
                    <h1 class="text-xl font-bold text-navy">Study Materials</h1>
                    <div class="flex items-center space-x-4">
                        <button class="bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition" onclick="openCreateModal()">
                            <i class="fas fa-plus mr-2"></i>Upload Material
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

        <!-- Main Content -->
        <main class="container mx-auto px-6 py-8">

            <!-- Flash Messages -->
            <?php if ($flash): ?>
            <div class="mb-6 p-4 rounded-lg <?php echo $flash['type'] === 'error' ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'; ?>">
                <?php echo htmlspecialchars($flash['text']); ?>
            </div>
            <?php endif; ?>

            
            <!-- Filters -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
                <form method="GET" class="space-y-4">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                        <select name="course_id" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                            <option value="">All Courses</option>
                            <?php foreach ($all_courses as $courseItem): ?>
                            <option value="<?php echo $courseItem['id']; ?>" <?php echo (isset($_GET['course_id']) && $_GET['course_id'] == $courseItem['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($courseItem['course_name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        
                        <select name="category" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                            <option value="">All Categories</option>
                            <?php foreach ($categories as $category): ?>
                            <option value="<?php echo $category; ?>" <?php echo (isset($_GET['category']) && $_GET['category'] == $category) ? 'selected' : ''; ?>>
                                <?php echo ucwords(str_replace('_', ' ', $category)); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        
                        <select name="target_audience" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                            <option value="">All Audiences</option>
                            <option value="students" <?php echo (isset($_GET['target_audience']) && $_GET['target_audience'] == 'students') ? 'selected' : ''; ?>>Students</option>
                            <option value="teachers" <?php echo (isset($_GET['target_audience']) && $_GET['target_audience'] == 'teachers') ? 'selected' : ''; ?>>Teachers</option>
                            <option value="both" <?php echo (isset($_GET['target_audience']) && $_GET['target_audience'] == 'both') ? 'selected' : ''; ?>>Both</option>
                        </select>
                        
                        <select name="status" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                            <option value="">All Status</option>
                            <option value="published" <?php echo (isset($_GET['status']) && $_GET['status'] == 'published') ? 'selected' : ''; ?>>Published</option>
                            <option value="draft" <?php echo (isset($_GET['status']) && $_GET['status'] == 'draft') ? 'selected' : ''; ?>>Draft</option>
                        </select>

                        <button type="submit" class="bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition">
                            <i class="fas fa-filter mr-1"></i>Filter
                        </button>
                    </div>
                    
                    <div class="relative">
                        <input type="text" name="search" value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>" placeholder="Search materials..." class="w-full pl-10 pr-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                        <i class="fas fa-search absolute left-3 top-3 text-gray-400"></i>
                    </div>
                </form>
            </div>

            <!-- Stats Cards -->
            <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-book-open text-blue-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $total_materials; ?></h3>
                    <p class="text-gray-600">Total Materials</p>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-user-graduate text-green-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $student_materials; ?></h3>
                    <p class="text-gray-600">Student Materials</p>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-orange-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-chalkboard-teacher text-orange-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $teacher_materials; ?></h3>
                    <p class="text-gray-600">Teacher Materials</p>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-purple-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-download text-purple-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $total_downloads; ?></h3>
                    <p class="text-gray-600">Total Downloads</p>
                </div>
            </div>

            <!-- Materials Grid -->
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-6">
                <?php if (empty($study_materials)): ?>
                <div class="col-span-full bg-white rounded-xl shadow-lg p-12 text-center">
                    <div class="text-gray-400 mb-4">
                        <i class="fas fa-book-open text-6xl"></i>
                    </div>
                    <h3 class="text-xl font-semibold text-gray-600 mb-2">No Educational Materials Found</h3>
                    <p class="text-gray-500 mb-4">
                        <?php if (!empty($filters)): ?>
                        No materials match your current filters. Try adjusting your search criteria.
                        <?php else: ?>
                        Start by uploading educational materials for students and teachers.
                        <?php endif; ?>
                    </p>
                    <button onclick="openCreateModal()" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-plus mr-2"></i>Upload Your First Material
                    </button>
                </div>
                <?php else: ?>
                <?php foreach ($study_materials as $material): ?>
                <div class="bg-white rounded-xl shadow-lg p-6 material-card">
                    <div class="flex justify-between items-start mb-3">
                        <div class="flex items-center space-x-2">
                            <div class="w-10 h-10 bg-blue-100 rounded-lg flex items-center justify-center">
                                <i class="<?php echo $material['file_icon']; ?>"></i>
                            </div>
                            <span class="px-2 py-1 text-xs rounded-full <?php echo $material['status'] === 'published' ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-800'; ?>">
                                <?php echo ucfirst($material['status']); ?>
                            </span>
                        </div>
                        <div class="flex flex-col items-end space-y-1">
                            <span class="px-2 py-1 bg-purple-100 text-purple-800 text-xs rounded-full">
                                <?php echo ucwords(str_replace('_', ' ', $material['category'])); ?>
                            </span>
                            <span class="px-2 py-1 text-xs rounded-full <?php 
    $audience = $material['target_audience'] ?? 'students';
    echo $audience === 'students' ? 'bg-blue-100 text-blue-800' : 
        ($audience === 'teachers' ? 'bg-orange-100 text-orange-800' : 'bg-teal-100 text-teal-800'); 
?>">
    <i class="fas fa-<?php 
        echo $audience === 'students' ? 'user-graduate' : 
            ($audience === 'teachers' ? 'chalkboard-teacher' : 'users'); 
    ?> mr-1"></i>
    <?php echo ucfirst($audience); ?>
</span>
                        </div>
                    </div>
                    
                    <h3 class="text-lg font-bold text-navy mb-2"><?php echo htmlspecialchars($material['title']); ?></h3>
                    <p class="text-sm text-gray-600 mb-2"><?php echo htmlspecialchars($material['course_name'] ?? 'No Course'); ?></p>
                    <p class="text-gray-700 text-sm mb-4 line-clamp-2"><?php echo htmlspecialchars($material['description']); ?></p>
                    
                    <div class="grid grid-cols-2 gap-2 mb-4 text-xs">
                        <div class="text-center">
                            <div class="font-semibold text-navy"><?php echo $material['download_count']; ?></div>
                            <div class="text-gray-500">Downloads</div>
                        </div>
                        <div class="text-center">
                            <div class="font-semibold text-navy"><?php echo $material['formatted_file_size']; ?></div>
                            <div class="text-gray-500">Size</div>
                        </div>
                    </div>
                    
                    <div class="text-xs text-gray-500 mb-4">
                        Uploaded: <?php echo date('M d, Y', strtotime($material['created_at'])); ?>
                    </div>
                    
                    <div class="flex space-x-2">
                        <button onclick="viewMaterial(<?php echo $material['id']; ?>)" class="flex-1 bg-purple text-white py-2 px-3 rounded-lg hover:bg-indigo-700 transition text-sm">
                            <i class="fas fa-eye mr-1"></i> View
                        </button>
                        <a href="?download=1&id=<?php echo $material['id']; ?>" class="bg-blue-100 text-blue-700 py-2 px-3 rounded-lg hover:bg-blue-200 transition text-sm text-center">
                            <i class="fas fa-download"></i>
                        </a>
                        <button onclick="editMaterial(<?php echo $material['id']; ?>)" class="bg-gray-100 text-gray-700 py-2 px-3 rounded-lg hover:bg-gray-200 transition text-sm">
                            <i class="fas fa-edit"></i>
                        </button>
                        <button onclick="deleteMaterial(<?php echo $material['id']; ?>)" class="bg-red-100 text-red-700 py-2 px-3 rounded-lg hover:bg-red-200 transition text-sm">
                            <i class="fas fa-trash"></i>
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
            
        </main>
    </div>

    <!-- View Material Modal -->
    <div id="viewModal" class="fixed inset-0 bg-black bg-opacity-50 hidden flex items-center justify-center z-50">
        <div class="bg-white rounded-xl p-6 w-full max-w-2xl mx-4 max-h-screen overflow-y-auto">
            <div class="flex justify-between items-center mb-6 pb-4 border-b">
                <h2 class="text-2xl font-bold text-navy" id="view_title"></h2>
                <button onclick="closeViewModal()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>
            
            <div class="space-y-6">
                <!-- Status and Audience Badges -->
                <div class="flex flex-wrap gap-2">
                    <span id="view_status_badge" class="px-3 py-1 text-sm rounded-full"></span>
                    <span id="view_audience_badge" class="px-3 py-1 text-sm rounded-full"></span>
                    <span id="view_category_badge" class="px-3 py-1 text-sm bg-purple-100 text-purple-800 rounded-full"></span>
                </div>

                <!-- Course Info -->
                <div class="bg-blue-50 border-l-4 border-blue-500 p-4 rounded">
                    <p class="text-sm text-blue-600 font-medium">Course</p>
                    <p class="text-lg text-blue-900 font-semibold" id="view_course"></p>
                </div>

                <!-- Description -->
                <div>
                    <h3 class="text-lg font-semibold text-navy mb-2">Description</h3>
                    <p class="text-gray-700 leading-relaxed" id="view_description"></p>
                </div>

                <!-- Statistics Grid -->
                <div>
                    <h3 class="text-lg font-semibold text-navy mb-3">Statistics</h3>
                    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                        <div class="bg-gradient-to-br from-blue-50 to-blue-100 p-4 rounded-lg text-center">
                            <i class="fas fa-download text-blue-600 text-2xl mb-2"></i>
                            <p class="text-2xl font-bold text-blue-900" id="view_downloads"></p>
                            <p class="text-xs text-blue-600">Downloads</p>
                        </div>
                        <div class="bg-gradient-to-br from-green-50 to-green-100 p-4 rounded-lg text-center">
                            <i class="fas fa-eye text-green-600 text-2xl mb-2"></i>
                            <p class="text-2xl font-bold text-green-900" id="view_views"></p>
                            <p class="text-xs text-green-600">Views</p>
                        </div>
                        <div class="bg-gradient-to-br from-yellow-50 to-yellow-100 p-4 rounded-lg text-center">
                            <i class="fas fa-star text-yellow-600 text-2xl mb-2"></i>
                            <p class="text-2xl font-bold text-yellow-900" id="view_rating"></p>
                            <p class="text-xs text-yellow-600">Rating</p>
                        </div>
                        <div class="bg-gradient-to-br from-purple-50 to-purple-100 p-4 rounded-lg text-center">
                            <i class="fas fa-file text-purple-600 text-2xl mb-2"></i>
                            <p class="text-lg font-bold text-purple-900" id="view_filesize"></p>
                            <p class="text-xs text-purple-600">File Size</p>
                        </div>
                    </div>
                </div>

                <!-- File Information -->
                <div>
                    <h3 class="text-lg font-semibold text-navy mb-3">File Information</h3>
                    <div class="bg-gray-50 p-4 rounded-lg space-y-2">
                        <div class="flex justify-between">
                            <span class="text-gray-600">File Name:</span>
                            <span class="font-medium text-navy" id="view_filename"></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">File Type:</span>
                            <span class="font-medium text-navy" id="view_filetype"></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Uploaded:</span>
                            <span class="font-medium text-navy" id="view_uploaded"></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Last Updated:</span>
                            <span class="font-medium text-navy" id="view_updated"></span>
                        </div>
                    </div>
                </div>

                <!-- Action Buttons -->
                <div class="flex space-x-3 pt-4 border-t">
                    <a id="view_download_btn" href="#" class="flex-1 bg-purple text-white py-3 px-4 rounded-lg hover:bg-indigo-700 transition text-center font-medium">
                        <i class="fas fa-download mr-2"></i>Download File
                    </a>
                    <button onclick="closeViewModal(); editMaterialFromView();" class="flex-1 bg-gray-200 text-gray-700 py-3 px-4 rounded-lg hover:bg-gray-300 transition font-medium">
                        <i class="fas fa-edit mr-2"></i>Edit Material
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Upload Material Modal -->
    <div id="createModal" class="fixed inset-0 bg-black bg-opacity-50 hidden flex items-center justify-center z-50">
        <div class="bg-white rounded-xl p-6 w-full max-w-lg mx-4 max-h-screen overflow-y-auto">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-xl font-bold text-navy">Upload Educational Material</h2>
                <button onclick="closeCreateModal()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            
            <form method="POST" enctype="multipart/form-data" class="space-y-4">
                <input type="hidden" name="action" value="create">
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Target Audience *</label>
                    <select name="target_audience" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                        <option value="">Select Audience</option>
                        <option value="students">Students Only</option>
                        <option value="teachers">Teachers Only</option>
                        <option value="both">Both Students & Teachers</option>
                    </select>
                    <p class="text-xs text-gray-500 mt-1">Who is this material intended for?</p>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Course *</label>
                    <select name="course_id" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                        <option value="">Select a Course</option>
                        <?php foreach ($all_courses as $courseItem): ?>
                        <option value="<?php echo $courseItem['id']; ?>"><?php echo htmlspecialchars($courseItem['course_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Material Title *</label>
                    <input type="text" name="title" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" placeholder="e.g., Algebra Study Guide or Teacher's Lesson Plan" required>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Category *</label>
                    <select name="category" id="create_category" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                        <option value="">Select Category</option>
                        <optgroup label="Student Materials">
                            <option value="study_guide">Study Guide</option>
                            <option value="worksheet">Worksheet</option>
                            <option value="notes">Notes</option>
                            
                            <option value="reference">Reference Material</option>
                        </optgroup>
                        <optgroup label="Teacher Materials">
                            <option value="lesson_plan">Lesson Plan</option>
                            <option value="teaching_guide">Teaching Guide</option>
                            <option value="answer_key">Answer Key</option>
                        </optgroup>
                        <optgroup label="Other">
                            <option value="other">Other</option>
                        </optgroup>
                    </select>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Description *</label>
                    <textarea name="description" rows="3" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" placeholder="Describe what this material covers and how it should be used..." required></textarea>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Status *</label>
                    <select name="status" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                        <option value="published">Published (Visible to users)</option>
                        <option value="draft">Draft (Not visible yet)</option>
                    </select>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Upload File *</label>
                    <input type="file" name="material_file" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.zip" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                    <p class="text-xs text-gray-500 mt-1">Supported: PDF, DOC, DOCX, PPT, PPTX, XLS, XLSX, TXT, ZIP. Max: 10MB</p>
                </div>
                
                <div class="flex space-x-2 pt-4">
                    <button type="button" onclick="closeCreateModal()" class="flex-1 bg-gray-200 text-gray-700 py-2 px-4 rounded-lg hover:bg-gray-300 transition">
                        Cancel
                    </button>
                    <button type="submit" class="flex-1 bg-purple text-white py-2 px-4 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-upload mr-2"></i>Upload Material
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Material Modal -->
    <div id="editModal" class="fixed inset-0 bg-black bg-opacity-50 hidden flex items-center justify-center z-50">
        <div class="bg-white rounded-xl p-6 w-full max-w-lg mx-4 max-h-screen overflow-y-auto">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-xl font-bold text-navy">Edit Educational Material</h2>
                <button onclick="closeEditModal()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            
            <form method="POST" class="space-y-4" id="editForm">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="material_id" id="edit_material_id">
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Target Audience *</label>
                    <select name="target_audience" id="edit_target_audience" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                        <option value="students">Students Only</option>
                        <option value="teachers">Teachers Only</option>
                        <option value="both">Both Students & Teachers</option>
                    </select>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Material Title *</label>
                    <input type="text" name="title" id="edit_title" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Category *</label>
                    <select name="category" id="edit_category" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                        <optgroup label="Student Materials">
                            <option value="study_guide">Study Guide</option>
                            <option value="worksheet">Worksheet</option>
                            <option value="notes">Notes</option>
                            <option value="notes">Past Papers</option>
                            <option value="reference">Reference Material</option>
                        </optgroup>
                        <optgroup label="Teacher Materials">
                            <option value="lesson_plan">Lesson Plan</option>
                            <option value="teaching_guide">Teaching Guide</option>
                            <option value="answer_key">Answer Key</option>
                        </optgroup>
                        <optgroup label="Other">
                            <option value="other">Other</option>
                        </optgroup>
                    </select>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Description *</label>
                    <textarea name="description" id="edit_description" rows="3" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required></textarea>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Status *</label>
                    <select name="status" id="edit_status" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                        <option value="published">Published</option>
                        <option value="draft">Draft</option>
                    </select>
                </div>
                
                <div class="flex space-x-2 pt-4">
                    <button type="button" onclick="closeEditModal()" class="flex-1 bg-gray-200 text-gray-700 py-2 px-4 rounded-lg hover:bg-gray-300 transition">
                        Cancel
                    </button>
                    <button type="submit" class="flex-1 bg-purple text-white py-2 px-4 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-save mr-2"></i>Update Material
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // Mobile sidebar toggle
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

        // Material data for JavaScript
        const materials = <?php echo json_encode($study_materials); ?>;

        // Modal functions
        function openCreateModal() {
            document.getElementById('createModal').classList.remove('hidden');
        }

        function closeCreateModal() {
            document.getElementById('createModal').classList.add('hidden');
        }

        function closeEditModal() {
            document.getElementById('editModal').classList.add('hidden');
        }

        let currentMaterialId = null;

        function viewMaterial(materialId) {
            const material = materials.find(m => m.id == materialId);
            if (!material) return;
            
            currentMaterialId = materialId;
            
            // Set title
            document.getElementById('view_title').textContent = material.title;
            
            // Set status badge
            const statusBadge = document.getElementById('view_status_badge');
            statusBadge.textContent = material.status.charAt(0).toUpperCase() + material.status.slice(1);
            statusBadge.className = material.status === 'published' 
                ? 'px-3 py-1 text-sm bg-green-100 text-green-800 rounded-full'
                : 'px-3 py-1 text-sm bg-gray-100 text-gray-800 rounded-full';
            
            // Set audience badge
            const audienceBadge = document.getElementById('view_audience_badge');
            const audience = material.target_audience || 'students';
            const audienceIcon = audience === 'students' ? 'fa-user-graduate' : 
                                 (audience === 'teachers' ? 'fa-chalkboard-teacher' : 'fa-users');
            const audienceColor = audience === 'students' ? 'bg-blue-100 text-blue-800' :
                                 (audience === 'teachers' ? 'bg-orange-100 text-orange-800' : 'bg-teal-100 text-teal-800');
            audienceBadge.innerHTML = `<i class="fas ${audienceIcon} mr-1"></i>${audience.charAt(0).toUpperCase() + audience.slice(1)}`;
            audienceBadge.className = `px-3 py-1 text-sm ${audienceColor} rounded-full`;
            
            // Set category badge
            const categoryBadge = document.getElementById('view_category_badge');
            categoryBadge.textContent = material.category.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
            
            // Set course
            document.getElementById('view_course').textContent = material.course_name || 'No Course Assigned';
            
            // Set description
            document.getElementById('view_description').textContent = material.description || 'No description available';
            
            // Set statistics
            document.getElementById('view_downloads').textContent = material.download_count || '0';
            document.getElementById('view_views').textContent = material.view_count || Math.floor(material.download_count * 2.5) || '0';
            document.getElementById('view_rating').textContent = material.rating || '4.5';
            document.getElementById('view_filesize').textContent = material.formatted_file_size || 'N/A';
            
            // Set file information
            document.getElementById('view_filename').textContent = material.file_name || 'Unknown';
            document.getElementById('view_filetype').textContent = (material.file_type || 'unknown').toUpperCase();
            
            // Format dates
            const uploadDate = new Date(material.created_at);
            const updateDate = new Date(material.updated_at || material.created_at);
            document.getElementById('view_uploaded').textContent = uploadDate.toLocaleDateString('en-US', { 
                year: 'numeric', month: 'short', day: 'numeric' 
            });
            document.getElementById('view_updated').textContent = updateDate.toLocaleDateString('en-US', { 
                year: 'numeric', month: 'short', day: 'numeric' 
            });
            
            // Set download button
            document.getElementById('view_download_btn').href = `?download=1&id=${material.id}`;
            
            // Show modal
            document.getElementById('viewModal').classList.remove('hidden');
        }

        function closeViewModal() {
            document.getElementById('viewModal').classList.add('hidden');
            currentMaterialId = null;
        }

        function editMaterialFromView() {
            if (currentMaterialId) {
                editMaterial(currentMaterialId);
            }
        }

        function editMaterial(materialId) {
            const material = materials.find(m => m.id == materialId);
            if (material) {
                document.getElementById('edit_material_id').value = material.id;
                document.getElementById('edit_title').value = material.title;
                document.getElementById('edit_description').value = material.description;
                document.getElementById('edit_category').value = material.category;
                document.getElementById('edit_status').value = material.status;
                document.getElementById('edit_target_audience').value = material.target_audience;
                
                document.getElementById('editModal').classList.remove('hidden');
            }
        }

        function deleteMaterial(materialId) {
            const material = materials.find(m => m.id == materialId);
            if (material && confirm(`Are you sure you want to delete "${material.title}"?\n\nThis action cannot be undone and will delete the file permanently.`)) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.innerHTML = `
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="material_id" value="${materialId}">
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