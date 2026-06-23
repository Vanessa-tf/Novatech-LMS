<?php
// past_papers_cont_dev.php - Past Papers Management for Content Developers

// Start session first
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'includes/config.php';
require_once 'includes/db.php';

// Check if user is logged in and is a Content Developer
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'content') {
    header('Location: login.php');
    exit();
}

// Get user info
if (!isset($_SESSION['user_id']) || !isset($_SESSION['first_name']) || !isset($_SESSION['last_name'])) {
    header('Location: logout.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$display_name = $_SESSION['first_name'] . ' ' . $_SESSION['last_name'];
$initials = strtoupper(substr($_SESSION['first_name'], 0, 1) . substr($_SESSION['last_name'], 0, 1));

// Flash message
$flash = null;

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // Handle past paper upload
    if (isset($_POST['action']) && $_POST['action'] === 'create' && !empty($_FILES['paper_file']['name'])) {
        $course_id = (int)$_POST['course_id'];
        $title = trim($_POST['title']);
        $description = trim($_POST['description']);
        $year = (int)$_POST['year'];
        $file = $_FILES['paper_file'];

        // Validate inputs
        $errors = [];
        if (empty($title) || empty($description) || empty($year)) {
            $errors[] = "All fields are required.";
        }
        if ($year < 2000 || $year > date('Y')) {
            $errors[] = "Invalid year.";
        }
        if ($file['error'] === UPLOAD_ERR_OK) {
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
                    $stmt = $pdo->prepare("
                        INSERT INTO exam_papers (course_id, title, description, file_link, year, uploaded_at)
                        VALUES (:course_id, :title, :description, :file_link, :year, NOW())
                    ");
                    $stmt->execute([
                        'course_id' => $course_id,
                        'title' => $title,
                        'description' => $description,
                        'file_link' => $file_link,
                        'year' => $year
                    ]);
                    $flash = ['text' => 'Past paper uploaded successfully!', 'type' => 'success'];
                } catch (PDOException $e) {
                    error_log("Error uploading past paper: " . $e->getMessage());
                    $errors[] = "Failed to save paper to database.";
                }
            } else {
                $errors[] = "Failed to move uploaded file.";
            }
        }
        
        if (!empty($errors)) {
            $flash = ['text' => implode('<br>', $errors), 'type' => 'error'];
        }
    }
    
    // Handle past paper update
    if (isset($_POST['action']) && $_POST['action'] === 'update') {
        $paper_id = (int)$_POST['paper_id'];
        $title = trim($_POST['title']);
        $description = trim($_POST['description']);
        $year = (int)$_POST['year'];
        $file = $_FILES['paper_file'] ?? null;

        $errors = [];
        $new_file_link = null;

        // Check if new file was uploaded
        if ($file && $file['error'] === UPLOAD_ERR_OK) {
            $allowed_types = ['application/pdf'];
            $max_size = 10 * 1024 * 1024; // 10MB
            
            if (!in_array($file['type'], $allowed_types)) {
                $errors[] = "Only PDF files are allowed.";
            }
            if ($file['size'] > $max_size) {
                $errors[] = "File size exceeds 10MB limit.";
            }

            if (empty($errors)) {
                // Get old file path to delete it later
                try {
                    $stmt = $pdo->prepare("SELECT file_link FROM exam_papers WHERE id = :id");
                    $stmt->execute(['id' => $paper_id]);
                    $old_paper = $stmt->fetch(PDO::FETCH_ASSOC);
                    $old_file_path = $old_paper ? __DIR__ . '/' . $old_paper['file_link'] : null;
                } catch (PDOException $e) {
                    error_log("Error fetching old file: " . $e->getMessage());
                }

                // Upload new file
                $upload_dir = __DIR__ . '/uploads/';
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0755, true);
                }
                
                $file_name = uniqid('nsc_paper_') . '_' . basename($file['name']);
                $file_path = $upload_dir . $file_name;
                $new_file_link = 'uploads/' . $file_name;

                if (move_uploaded_file($file['tmp_name'], $file_path)) {
                    // Delete old file if it exists
                    if ($old_file_path && file_exists($old_file_path)) {
                        unlink($old_file_path);
                    }
                } else {
                    $errors[] = "Failed to upload new file.";
                    $new_file_link = null;
                }
            }
        }

        if (empty($errors)) {
            try {
                if ($new_file_link) {
                    // Update with new file
                    $stmt = $pdo->prepare("
                        UPDATE exam_papers 
                        SET title = :title, description = :description, year = :year, file_link = :file_link
                        WHERE id = :id
                    ");
                    $stmt->execute([
                        'title' => $title,
                        'description' => $description,
                        'year' => $year,
                        'file_link' => $new_file_link,
                        'id' => $paper_id
                    ]);
                } else {
                    // Update without file
                    $stmt = $pdo->prepare("
                        UPDATE exam_papers 
                        SET title = :title, description = :description, year = :year
                        WHERE id = :id
                    ");
                    $stmt->execute([
                        'title' => $title,
                        'description' => $description,
                        'year' => $year,
                        'id' => $paper_id
                    ]);
                }
                $flash = ['text' => 'Past paper updated successfully!', 'type' => 'success'];
            } catch (PDOException $e) {
                error_log("Error updating past paper: " . $e->getMessage());
                $flash = ['text' => 'Failed to update past paper.', 'type' => 'error'];
            }
        } else {
            $flash = ['text' => implode('<br>', $errors), 'type' => 'error'];
        }
    }
    
    // Handle past paper deletion
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $paper_id = (int)$_POST['paper_id'];
        
        try {
            // Get file path before deleting
            $stmt = $pdo->prepare("SELECT file_link FROM exam_papers WHERE id = :id");
            $stmt->execute(['id' => $paper_id]);
            $paper = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($paper) {
                // Delete from database
                $stmt = $pdo->prepare("DELETE FROM exam_papers WHERE id = :id");
                $stmt->execute(['id' => $paper_id]);
                
                // Delete file from server
                $file_path = __DIR__ . '/' . $paper['file_link'];
                if (file_exists($file_path)) {
                    unlink($file_path);
                }
                
                $flash = ['text' => 'Past paper deleted successfully!', 'type' => 'success'];
            }
        } catch (PDOException $e) {
            error_log("Error deleting past paper: " . $e->getMessage());
            $flash = ['text' => 'Failed to delete past paper.', 'type' => 'error'];
        }
    }
}

// Get filter parameters
$filters = [];
$where = [];
$params = [];

if (!empty($_GET['course_id'])) {
    $where[] = "ep.course_id = :course_id";
    $params['course_id'] = (int)$_GET['course_id'];
}
if (!empty($_GET['year'])) {
    $where[] = "ep.year = :year";
    $params['year'] = (int)$_GET['year'];
}
if (!empty($_GET['search'])) {
    $where[] = "(ep.title LIKE :search OR ep.description LIKE :search)";
    $params['search'] = '%' . $_GET['search'] . '%';
}

$whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

// Fetch all courses
try {
    $stmt = $pdo->query("SELECT id, course_name FROM courses ORDER BY course_name");
    $all_courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching courses: " . $e->getMessage());
    $all_courses = [];
}

// Fetch past papers
try {
    $stmt = $pdo->prepare("
        SELECT ep.*, c.course_name
        FROM exam_papers ep
        JOIN courses c ON ep.course_id = c.id
        $whereClause
        ORDER BY ep.year DESC, c.course_name
    ");
    $stmt->execute($params);
    $past_papers = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching past papers: " . $e->getMessage());
    $past_papers = [];
}

// Calculate statistics
try {
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM exam_papers");
    $total_papers = $stmt->fetchColumn();
    
    $stmt = $pdo->query("SELECT COUNT(DISTINCT year) as total FROM exam_papers");
    $total_years = $stmt->fetchColumn();
    
    $stmt = $pdo->query("SELECT COUNT(DISTINCT course_id) as total FROM exam_papers");
    $total_courses = $stmt->fetchColumn();
    
    // Get most recent year
    $stmt = $pdo->query("SELECT MAX(year) as latest FROM exam_papers");
    $latest_year = $stmt->fetchColumn() ?? date('Y');
} catch (PDOException $e) {
    error_log("Error calculating statistics: " . $e->getMessage());
    $total_papers = 0;
    $total_years = 0;
    $total_courses = 0;
    $latest_year = date('Y');
}

// Get unique years for filter
try {
    $stmt = $pdo->query("SELECT DISTINCT year FROM exam_papers ORDER BY year DESC");
    $years = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    $years = [];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Past Papers - Content Developer Dashboard - NovaTech FET College</title>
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
        .paper-card { 
            transition: transform 0.3s ease, box-shadow 0.3s ease; 
            border-radius: 1rem;
        }
        .paper-card:hover { 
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
                        <a href="study_materials_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition">
                            <i class="fas fa-book-open mr-3"></i>
                            <span>Study Materials</span>
                        </a>
                    </li>
                    <li>
                        <a href="past_papers_cont_dev.php" class="flex items-center p-2 rounded-lg bg-purple text-white">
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
                    <h1 class="text-xl font-bold text-navy">Past Papers Management</h1>
                    <div class="flex items-center space-x-4">
                        <button class="bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition" onclick="openCreateModal()">
                            <i class="fas fa-plus mr-2"></i>Upload Past Paper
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
                <?php echo $flash['text']; ?>
            </div>
            <?php endif; ?>

            <!-- Filters -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
                <form method="GET" class="space-y-4">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                        <select name="course_id" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                            <option value="">All Courses</option>
                            <?php foreach ($all_courses as $courseItem): ?>
                            <option value="<?php echo $courseItem['id']; ?>" <?php echo (isset($_GET['course_id']) && $_GET['course_id'] == $courseItem['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($courseItem['course_name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        
                        <select name="year" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                            <option value="">All Years</option>
                            <?php foreach ($years as $year): ?>
                            <option value="<?php echo $year; ?>" <?php echo (isset($_GET['year']) && $_GET['year'] == $year) ? 'selected' : ''; ?>>
                                <?php echo $year; ?>
                            </option>
                            <?php endforeach; ?>
                        </select>

                        <button type="submit" class="bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition">
                            <i class="fas fa-filter mr-1"></i>Filter
                        </button>
                        
                        <a href="past_papers_cont_dev.php" class="bg-gray-200 text-gray-700 px-4 py-2 rounded-lg hover:bg-gray-300 transition text-center">
                            <i class="fas fa-redo mr-1"></i>Reset
                        </a>
                    </div>
                    
                    <div class="relative">
                        <input type="text" name="search" value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>" placeholder="Search past papers..." class="w-full pl-10 pr-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                        <i class="fas fa-search absolute left-3 top-3 text-gray-400"></i>
                    </div>
                </form>
            </div>

            <!-- Stats Cards -->
            <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-file-pdf text-blue-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $total_papers; ?></h3>
                    <p class="text-gray-600">Total Past Papers</p>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-book text-green-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $total_courses; ?></h3>
                    <p class="text-gray-600">Courses Covered</p>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-orange-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-calendar text-orange-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $total_years; ?></h3>
                    <p class="text-gray-600">Years Available</p>
                </div>
                <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                    <div class="w-12 h-12 bg-purple-100 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fas fa-clock text-purple-600"></i>
                    </div>
                    <h3 class="text-2xl font-bold text-navy"><?php echo $latest_year; ?></h3>
                    <p class="text-gray-600">Latest Year</p>
                </div>
            </div>

            <!-- Past Papers Grid -->
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-6">
                <?php if (empty($past_papers)): ?>
                <div class="col-span-full bg-white rounded-xl shadow-lg p-12 text-center">
                    <div class="text-gray-400 mb-4">
                        <i class="fas fa-file-pdf text-6xl"></i>
                    </div>
                    <h3 class="text-xl font-semibold text-gray-600 mb-2">No Past Papers Found</h3>
                    <p class="text-gray-500 mb-4">
                        <?php if (!empty($filters)): ?>
                        No past papers match your current filters. Try adjusting your search criteria.
                        <?php else: ?>
                        Start by uploading NSC past papers for your courses.
                        <?php endif; ?>
                    </p>
                    <button onclick="openCreateModal()" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-plus mr-2"></i>Upload Your First Past Paper
                    </button>
                </div>
                <?php else: ?>
                <?php foreach ($past_papers as $paper): ?>
                <div class="bg-white rounded-xl shadow-lg p-6 paper-card">
                    <div class="flex justify-between items-start mb-3">
                        <div class="flex items-center space-x-2">
                            <div class="w-10 h-10 bg-red-100 rounded-lg flex items-center justify-center">
                                <i class="fas fa-file-pdf text-red-600"></i>
                            </div>
                            <span class="px-2 py-1 text-xs rounded-full bg-blue-100 text-blue-800">
                                <?php echo htmlspecialchars($paper['year']); ?>
                            </span>
                        </div>
                        <span class="px-2 py-1 bg-purple-100 text-purple-800 text-xs rounded-full">
                            <?php echo htmlspecialchars($paper['course_name']); ?>
                        </span>
                    </div>
                    
                    <h3 class="text-lg font-bold text-navy mb-2"><?php echo htmlspecialchars($paper['title']); ?></h3>
                    <p class="text-gray-700 text-sm mb-4 line-clamp-2"><?php echo htmlspecialchars($paper['description']); ?></p>
                    
                    <div class="text-xs text-gray-500 mb-4">
                        Uploaded: <?php echo isset($paper['uploaded_at']) ? date('M d, Y', strtotime($paper['uploaded_at'])) : 'N/A'; ?>
                    </div>
                    
                    <div class="flex space-x-2">
                        <button onclick="viewPaper(<?php echo $paper['id']; ?>)" class="flex-1 bg-purple text-white py-2 px-3 rounded-lg hover:bg-indigo-700 transition text-sm">
                            <i class="fas fa-eye mr-1"></i> View
                        </button>
                        <?php if (!empty($paper['file_link']) && file_exists(__DIR__ . '/' . $paper['file_link'])): ?>
                        <a href="<?php echo htmlspecialchars($paper['file_link']); ?>" target="_blank" class="bg-blue-100 text-blue-700 py-2 px-3 rounded-lg hover:bg-blue-200 transition text-sm text-center">
                            <i class="fas fa-download"></i>
                        </a>
                        <?php endif; ?>
                        <button onclick="editPaper(<?php echo $paper['id']; ?>)" class="bg-gray-100 text-gray-700 py-2 px-3 rounded-lg hover:bg-gray-200 transition text-sm">
                            <i class="fas fa-edit"></i>
                        </button>
                        <button onclick="deletePaper(<?php echo $paper['id']; ?>)" class="bg-red-100 text-red-700 py-2 px-3 rounded-lg hover:bg-red-200 transition text-sm">
                            <i class="fas fa-trash"></i>
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
            
        </main>
    </div>

    <!-- View Paper Modal -->
    <div id="viewModal" class="fixed inset-0 bg-black bg-opacity-50 hidden flex items-center justify-center z-50">
        <div class="bg-white rounded-xl p-6 w-full max-w-2xl mx-4 max-h-screen overflow-y-auto">
            <div class="flex justify-between items-center mb-6 pb-4 border-b">
                <h2 class="text-2xl font-bold text-navy" id="view_title"></h2>
                <button onclick="closeViewModal()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>
            
            <div class="space-y-6">
                <div class="flex flex-wrap gap-2">
                    <span id="view_year_badge" class="px-3 py-1 text-sm bg-blue-100 text-blue-800 rounded-full"></span>
                    <span id="view_course_badge" class="px-3 py-1 text-sm bg-purple-100 text-purple-800 rounded-full"></span>
                </div>

                <div>
                    <h3 class="text-lg font-semibold text-navy mb-2">Description</h3>
                    <p class="text-gray-700 leading-relaxed" id="view_description"></p>
                </div>

                <div>
                    <h3 class="text-lg font-semibold text-navy mb-3">File Information</h3>
                    <div class="bg-gray-50 p-4 rounded-lg space-y-2">
                        <div class="flex justify-between">
                            <span class="text-gray-600">Uploaded:</span>
                            <span class="font-medium text-navy" id="view_uploaded"></span>
                        </div>
                    </div>
                </div>

                <div class="flex space-x-3 pt-4 border-t">
                    <a id="view_download_btn" href="#" target="_blank" class="flex-1 bg-purple text-white py-3 px-4 rounded-lg hover:bg-indigo-700 transition text-center font-medium">
                        <i class="fas fa-download mr-2"></i>Download PDF
                    </a>
                    <button onclick="closeViewModal(); editPaperFromView();" class="flex-1 bg-gray-200 text-gray-700 py-3 px-4 rounded-lg hover:bg-gray-300 transition font-medium">
                        <i class="fas fa-edit mr-2"></i>Edit Paper
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Upload Paper Modal -->
    <div id="createModal" class="fixed inset-0 bg-black bg-opacity-50 hidden flex items-center justify-center z-50">
        <div class="bg-white rounded-xl p-6 w-full max-w-lg mx-4 max-h-screen overflow-y-auto">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-xl font-bold text-navy">Upload NSC Past Paper</h2>
                <button onclick="closeCreateModal()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            
            <form method="POST" enctype="multipart/form-data" class="space-y-4">
                <input type="hidden" name="action" value="create">
                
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
                    <label class="block text-sm font-medium text-gray-700 mb-1">Paper Title *</label>
                    <input type="text" name="title" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" placeholder="e.g., NSC Mathematics Paper 1 2023" required>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Year *</label>
                    <input type="number" name="year" min="2000" max="<?php echo date('Y'); ?>" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" placeholder="<?php echo date('Y'); ?>" required>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Description *</label>
                    <textarea name="description" rows="3" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" placeholder="Describe the content of this past paper..." required></textarea>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Upload PDF *</label>
                    <input type="file" name="paper_file" accept=".pdf" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                    <p class="text-xs text-gray-500 mt-1">Only PDF files. Max: 10MB</p>
                </div>
                
                <div class="flex space-x-2 pt-4">
                    <button type="button" onclick="closeCreateModal()" class="flex-1 bg-gray-200 text-gray-700 py-2 px-4 rounded-lg hover:bg-gray-300 transition">
                        Cancel
                    </button>
                    <button type="submit" class="flex-1 bg-purple text-white py-2 px-4 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-upload mr-2"></i>Upload Paper
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Paper Modal -->
    <div id="editModal" class="fixed inset-0 bg-black bg-opacity-50 hidden flex items-center justify-center z-50">
        <div class="bg-white rounded-xl p-6 w-full max-w-lg mx-4 max-h-screen overflow-y-auto">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-xl font-bold text-navy">Edit Past Paper</h2>
                <button onclick="closeEditModal()" class="text-gray-400 hover:text-gray-600">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            
            <form method="POST" enctype="multipart/form-data" class="space-y-4" id="editForm">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="paper_id" id="edit_paper_id">
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Paper Title *</label>
                    <input type="text" name="title" id="edit_title" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Year *</label>
                    <input type="number" name="year" id="edit_year" min="2000" max="<?php echo date('Y'); ?>" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Description *</label>
                    <textarea name="description" id="edit_description" rows="3" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent" required></textarea>
                </div>
                
                <div class="border-t pt-4">
                    <label class="block text-sm font-medium text-gray-700 mb-1">Replace PDF File (Optional)</label>
                    <input type="file" name="paper_file" accept=".pdf" class="w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                    <p class="text-xs text-gray-500 mt-1">Leave empty to keep the current file. Upload a new PDF to replace it.</p>
                    <div id="current_file_info" class="mt-2 p-2 bg-blue-50 rounded text-sm text-blue-700">
                        <i class="fas fa-file-pdf mr-1"></i>
                        Current file: <span id="current_file_name"></span>
                    </div>
                </div>
                
                <div class="flex space-x-2 pt-4">
                    <button type="button" onclick="closeEditModal()" class="flex-1 bg-gray-200 text-gray-700 py-2 px-4 rounded-lg hover:bg-gray-300 transition">
                        Cancel
                    </button>
                    <button type="submit" class="flex-1 bg-purple text-white py-2 px-4 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-save mr-2"></i>Update Paper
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

        // Past papers data for JavaScript
        const papers = <?php echo json_encode($past_papers); ?>;

        // Modal functions
        function openCreateModal() {
            document.getElementById('createModal').classList.remove('hidden');
        }

        function closeCreateModal() {
            document.getElementById('createModal').classList.add('hidden');
        }

        function closeEditModal() {
            document.getElementById('editModal').classList.add('hidden');
            // Reset file input and display
            const editFileInput = document.querySelector('#editForm input[name="paper_file"]');
            if (editFileInput) {
                editFileInput.value = '';
            }
            const currentFileInfo = document.getElementById('current_file_info');
            if (currentFileInfo) {
                currentFileInfo.className = 'mt-2 p-2 bg-blue-50 rounded text-sm text-blue-700';
            }
        }

        function closeViewModal() {
            document.getElementById('viewModal').classList.add('hidden');
            currentPaperId = null;
        }

        let currentPaperId = null;

        function viewPaper(paperId) {
            const paper = papers.find(p => p.id == paperId);
            if (!paper) return;
            
            currentPaperId = paperId;
            
            document.getElementById('view_title').textContent = paper.title;
            document.getElementById('view_year_badge').textContent = 'Year: ' + paper.year;
            document.getElementById('view_course_badge').textContent = paper.course_name;
            document.getElementById('view_description').textContent = paper.description || 'No description available';
            document.getElementById('view_uploaded').textContent = paper.uploaded_at ? new Date(paper.uploaded_at).toLocaleDateString('en-US', { 
                year: 'numeric', month: 'short', day: 'numeric' 
            }) : 'N/A';
            document.getElementById('view_download_btn').href = paper.file_link;
            
            document.getElementById('viewModal').classList.remove('hidden');
        }

        function editPaperFromView() {
            if (currentPaperId) {
                editPaper(currentPaperId);
            }
        }

        function editPaper(paperId) {
            const paper = papers.find(p => p.id == paperId);
            if (paper) {
                document.getElementById('edit_paper_id').value = paper.id;
                document.getElementById('edit_title').value = paper.title;
                document.getElementById('edit_description').value = paper.description;
                document.getElementById('edit_year').value = paper.year;
                
                // Show current file name
                if (paper.file_link) {
                    const fileName = paper.file_link.split('/').pop();
                    document.getElementById('current_file_name').textContent = fileName;
                } else {
                    document.getElementById('current_file_name').textContent = 'No file';
                }
                
                document.getElementById('editModal').classList.remove('hidden');
            }
        }

        // Add file change indicator for edit form
        document.addEventListener('DOMContentLoaded', function() {
            const editFileInput = document.querySelector('#editForm input[name="paper_file"]');
            if (editFileInput) {
                editFileInput.addEventListener('change', function() {
                    const currentFileInfo = document.getElementById('current_file_info');
                    if (this.files.length > 0) {
                        currentFileInfo.className = 'mt-2 p-2 bg-green-50 rounded text-sm text-green-700 border border-green-200';
                        currentFileInfo.innerHTML = `
                            <i class="fas fa-check-circle mr-1"></i>
                            New file selected: <strong>${this.files[0].name}</strong>
                            <br><small class="text-xs">The old file will be replaced when you click Update Paper</small>
                        `;
                    } else {
                        currentFileInfo.className = 'mt-2 p-2 bg-blue-50 rounded text-sm text-blue-700';
                    }
                });
            }
        });

        function deletePaper(paperId) {
            const paper = papers.find(p => p.id == paperId);
            if (paper && confirm(`Are you sure you want to delete "${paper.title}"?\n\nThis action cannot be undone and will delete the PDF file permanently.`)) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.innerHTML = `
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="paper_id" value="${paperId}">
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