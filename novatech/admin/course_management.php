<?php
// admin/course_management.php
require_once '../includes/config.php';
require_once '../includes/db.php';

// Check if admin is logged in
requireRole(ROLE_ADMIN);

$conn = getDatabaseConnection();

// Handle AJAX requests for quick actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    
    $action = $_POST['ajax_action'];
    $materialId = $_POST['material_id'] ?? 0;
    
    try {
        switch($action) {
            case 'quick_publish':
                $stmt = $conn->prepare("UPDATE study_materials SET status = 'published', updated_at = NOW() WHERE id = ?");
                $stmt->execute([$materialId]);
                echo json_encode(['success' => true, 'message' => 'Content published successfully']);
                break;
                
            case 'quick_archive':
                $stmt = $conn->prepare("UPDATE study_materials SET status = 'archived', updated_at = NOW() WHERE id = ?");
                $stmt->execute([$materialId]);
                echo json_encode(['success' => true, 'message' => 'Content archived successfully']);
                break;
                
            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
        }
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    }
    exit();
}

// Get filter parameters
$statusFilter = $_GET['status'] ?? 'all';
$categoryFilter = $_GET['category'] ?? 'all';
$courseFilter = $_GET['course'] ?? 'all';
$searchQuery = $_GET['search'] ?? '';

// Build query
$sql = "SELECT sm.*, c.course_name, 
        sm.uploaded_by as uploader_id
        FROM study_materials sm
        LEFT JOIN courses c ON sm.course_id = c.id
        WHERE 1=1";

$params = [];

if ($statusFilter !== 'all') {
    $sql .= " AND sm.status = ?";
    $params[] = $statusFilter;
}

if ($categoryFilter !== 'all') {
    $sql .= " AND sm.category = ?";
    $params[] = $categoryFilter;
}

if ($courseFilter !== 'all') {
    $sql .= " AND sm.course_id = ?";
    $params[] = $courseFilter;
}

if (!empty($searchQuery)) {
    $sql .= " AND (sm.title LIKE ? OR sm.description LIKE ?)";
    $params[] = "%$searchQuery%";
    $params[] = "%$searchQuery%";
}

$sql .= " ORDER BY sm.created_at DESC";

$stmt = $conn->prepare($sql);
$stmt->execute($params);
$materials = $stmt->fetchAll();

// Get uploader names
foreach ($materials as &$material) {
    try {
        $userStmt = $conn->prepare("SELECT CONCAT(first_name, ' ', last_name) as full_name, role FROM users WHERE id = ?");
        $userStmt->execute([$material['uploader_id']]);
        $user = $userStmt->fetch();
        $material['uploader_name'] = $user ? $user['full_name'] : 'User #' . $material['uploader_id'];
        $material['uploader_role'] = $user ? $user['role'] : 'unknown';
    } catch (PDOException $e) {
        $material['uploader_name'] = 'User #' . $material['uploader_id'];
        $material['uploader_role'] = 'unknown';
    }
}
unset($material);

// Get statistics
$stats = [];
$statsQuery = $conn->query("
    SELECT c.course_name, c.id, COUNT(sm.id) as material_count
    FROM courses c
    LEFT JOIN study_materials sm ON c.id = sm.course_id AND sm.status = 'published'
    GROUP BY c.id, c.course_name
    ORDER BY c.course_name
");
$stats = $statsQuery->fetchAll();

// Get counts for tabs
$statusCounts = $conn->query("
    SELECT status, COUNT(*) as count
    FROM study_materials
    GROUP BY status
")->fetchAll(PDO::FETCH_KEY_PAIR);

// Get all courses for filter dropdown
$courses = $conn->query("SELECT id, course_name FROM courses ORDER BY course_name")->fetchAll();

// Define category icons
$categoryIcons = [
    'study_guide' => 'fa-book-open',
    'reference' => 'fa-bookmark',
    'worksheet' => 'fa-file-alt',
    'notes' => 'fa-sticky-note',
    'lesson_plan' => 'fa-chalkboard-teacher',
    'teaching_guide' => 'fa-user-graduate',
    'answer_key' => 'fa-key',
    'other' => 'fa-file'
];

$fileTypeIcons = [
    'PDF' => 'fa-file-pdf',
    'DOCX' => 'fa-file-word',
    'DOC' => 'fa-file-word',
    'XLSX' => 'fa-file-excel',
    'XLS' => 'fa-file-excel',
    'PPTX' => 'fa-file-powerpoint',
    'PPT' => 'fa-file-powerpoint',
    'ZIP' => 'fa-file-archive',
    'MP4' => 'fa-file-video',
    'AVI' => 'fa-file-video'
];

// Get admin info
$adminName = $_SESSION['name'] ?? 'Admin';
$adminInitials = isset($_SESSION['first_name']) && isset($_SESSION['last_name']) 
    ? substr($_SESSION['first_name'], 0, 1) . substr($_SESSION['last_name'], 0, 1)
    : 'AD';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course & Content Management - NovaTech FET College</title>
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
        .dashboard-card { 
            transition: transform 0.3s ease, box-shadow 0.3s ease; 
        }
        .dashboard-card:hover { 
            transform: translateY(-5px); 
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15); 
        }
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .active-nav-item {
            background-color: var(--gold) !important;
            color: var(--navy) !important;
        }
        .status-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 9999px;
            font-size: 0.75rem;
            font-weight: 500;
        }
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
        }
        .modal.active {
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .modal-content {
            background-color: white;
            padding: 2rem;
            border-radius: 1rem;
            max-width: 500px;
            width: 90%;
            animation: slideIn 0.3s ease;
        }
        @keyframes slideIn {
            from { transform: translateY(-50px); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }
        .bulk-actions-bar {
            position: fixed;
            bottom: -100px;
            left: 0;
            right: 0;
            background-color: var(--navy);
            color: white;
            padding: 1rem;
            box-shadow: 0 -4px 6px rgba(0,0,0,0.1);
            transition: bottom 0.3s ease;
            z-index: 100;
        }
        .bulk-actions-bar.active {
            bottom: 0;
        }
        .loading-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.7);
            z-index: 9999;
            align-items: center;
            justify-content: center;
        }
        .loading-overlay.active {
            display: flex;
        }
    </style>
</head>
<body class="bg-beige">
    <!-- Loading Overlay -->
    <div class="loading-overlay" id="loadingOverlay">
        <div class="text-center">
            <i class="fas fa-spinner fa-spin text-6xl text-gold mb-4"></i>
            <p class="text-white text-xl">Processing...</p>
        </div>
    </div>

    <!-- Overlay for mobile sidebar -->
    <div class="overlay" id="overlay"></div>
    
    <!-- Sidebar -->
    <div class="sidebar bg-navy text-white w-64 fixed h-screen overflow-y-auto" id="sidebar">
        <div class="p-6">
            <div class="flex items-center justify-between mb-10">
                <div class="flex items-center">
                    <div class="w-10 h-10 bg-gold rounded-lg flex items-center justify-center mr-3">
                        <i class="fas fa-graduation-cap text-navy"></i>
                    </div>
                    <span class="text-xl font-bold">NovaTech <span class="text-gold">FET</span></span>
                </div>
                <button class="text-white md:hidden" id="closeSidebar">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            
            <!-- Admin Profile -->
            <div class="mb-8 p-4 bg-white bg-opacity-10 rounded-lg">
                <div class="flex items-center">
                    <div class="w-12 h-12 bg-gold rounded-full flex items-center justify-center mr-3">
                        <span class="text-navy font-bold"><?= htmlspecialchars($adminInitials) ?></span>
                    </div>
                    <div>
                        <h3 class="font-semibold">Admin Panel</h3>
                        <p class="text-sm text-gold"><?= htmlspecialchars($adminName) ?></p>
                    </div>
                </div>
            </div>
            
            <!-- Navigation -->
            <nav>
                <ul class="space-y-2">
                    <li><a href="admin_dashboard.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-tachometer-alt mr-3"></i> Dashboard</a></li>
                    <li><a href="user_management.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-users mr-3"></i> User Management</a></li>
                    <li><a href="course_management.php" class="flex items-center p-2 rounded-lg active-nav-item"><i class="fas fa-book mr-3"></i> Course & Content</a></li>
                    <li><a href="payment_monitoring.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-credit-card mr-3"></i> Payment Monitoring</a></li>
                    <li><a href="analytics_reports.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-chart-line mr-3"></i> Analytics & Reports</a></li>
                    <li><a href="announcements.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-bullhorn mr-3"></i> Announcements</a></li>
                    <li><a href="settings.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-cog mr-3"></i> Settings</a></li>
                    <li><a href="logout.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-sign-out-alt mr-3"></i> Logout</a></li>
                </ul>
            </nav>
        </div>
    </div>

    <!-- Main Content -->
    <div class="md:ml-64">
        <!-- Top Navigation -->
        <header class="bg-white shadow-md relative z-50">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton">
                        <i class="fas fa-bars text-xl"></i>
                    </button>
                    <h1 class="text-xl font-bold text-navy">Course & Content Management</h1>
                    <div class="flex items-center space-x-4">
                        <div class="hidden md:block">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                    <span class="text-navy font-bold text-sm"><?= htmlspecialchars($adminInitials) ?></span>
                                </div>
                                <span class="text-navy"><?= htmlspecialchars($adminName) ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Content Area -->
        <main class="container mx-auto px-6 py-8">
            <!-- Success/Error Messages -->
            <?php if (isset($_SESSION['success_message'])): ?>
                <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded-lg mb-6 flex items-center justify-between">
                    <div>
                        <i class="fas fa-check-circle mr-2"></i>
                        <?= htmlspecialchars($_SESSION['success_message']) ?>
                    </div>
                    <button onclick="this.parentElement.remove()" class="text-green-700 hover:text-green-900">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <?php unset($_SESSION['success_message']); ?>
            <?php endif; ?>

            <?php if (isset($_SESSION['error_message'])): ?>
                <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg mb-6 flex items-center justify-between">
                    <div>
                        <i class="fas fa-exclamation-circle mr-2"></i>
                        <?= htmlspecialchars($_SESSION['error_message']) ?>
                    </div>
                    <button onclick="this.parentElement.remove()" class="text-red-700 hover:text-red-900">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <?php unset($_SESSION['error_message']); ?>
            <?php endif; ?>

            <!-- Header with Actions -->
            <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-navy">Content Library</h1>
                    <p class="text-gray-600 mt-1">Manage educational materials and resources</p>
                </div>
                <div class="flex gap-3">
                    <button onclick="window.location.href='upload_content.php'" class="bg-gold text-navy font-bold py-2 px-6 rounded-lg hover:bg-yellow-500 transition">
                        <i class="fas fa-plus mr-2"></i>Add Content
                    </button>
                    <button onclick="exportContent()" class="bg-white text-navy border-2 border-navy font-bold py-2 px-6 rounded-lg hover:bg-gray-50 transition">
                        <i class="fas fa-download mr-2"></i>Export
                    </button>
                </div>
            </div>

            <!-- Statistics Cards -->
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6 mb-8">
                <?php 
                $iconArray = ['calculator', 'book', 'atom', 'laptop'];
                $colorArray = ['blue', 'green', 'purple', 'yellow'];
                $index = 0;
                foreach (array_slice($stats, 0, 4) as $stat): 
                    $icon = $iconArray[$index % count($iconArray)];
                    $color = $colorArray[$index % count($colorArray)];
                ?>
                <div class="bg-white rounded-xl shadow-lg p-6 dashboard-card cursor-pointer" onclick="filterByCourse(<?= $stat['id'] ?>)">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-lg font-bold text-navy"><?= htmlspecialchars($stat['course_name']) ?></h3>
                            <p class="text-sm text-gray-600"><?= $stat['material_count'] ?> materials</p>
                        </div>
                        <div class="w-12 h-12 bg-<?= $color ?>-100 rounded-lg flex items-center justify-center">
                            <i class="fas fa-<?= $icon ?> text-<?= $color ?>-600"></i>
                        </div>
                    </div>
                </div>
                <?php 
                    $index++;
                endforeach; 
                ?>
            </div>

            <!-- Quick Stats -->
            <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-8">
                <div class="bg-white rounded-lg shadow p-4">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-gray-600">Total Content</p>
                            <p class="text-2xl font-bold text-navy"><?= count($materials) ?></p>
                        </div>
                        <i class="fas fa-file-alt text-3xl text-blue-500"></i>
                    </div>
                </div>
                <div class="bg-white rounded-lg shadow p-4">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-gray-600">Published</p>
                            <p class="text-2xl font-bold text-green-600"><?= $statusCounts['published'] ?? 0 ?></p>
                        </div>
                        <i class="fas fa-check-circle text-3xl text-green-500"></i>
                    </div>
                </div>
                <div class="bg-white rounded-lg shadow p-4">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-gray-600">Pending</p>
                            <p class="text-2xl font-bold text-yellow-600"><?= $statusCounts['draft'] ?? 0 ?></p>
                        </div>
                        <i class="fas fa-clock text-3xl text-yellow-500"></i>
                    </div>
                </div>
                <div class="bg-white rounded-lg shadow p-4">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-sm text-gray-600">Archived</p>
                            <p class="text-2xl font-bold text-red-600"><?= $statusCounts['archived'] ?? 0 ?></p>
                        </div>
                        <i class="fas fa-archive text-3xl text-red-500"></i>
                    </div>
                </div>
            </div>

            <!-- Filters and Search -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
                <form method="GET" action="" id="filterForm" class="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">
                            <i class="fas fa-search mr-1"></i> Search
                        </label>
                        <input type="text" name="search" value="<?= htmlspecialchars($searchQuery) ?>" 
                               placeholder="Search content..." 
                               class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">
                            <i class="fas fa-info-circle mr-1"></i> Status
                        </label>
                        <select name="status" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Status</option>
                            <option value="published" <?= $statusFilter === 'published' ? 'selected' : '' ?>>Published</option>
                            <option value="draft" <?= $statusFilter === 'draft' ? 'selected' : '' ?>>Pending</option>
                            <option value="archived" <?= $statusFilter === 'archived' ? 'selected' : '' ?>>Archived</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">
                            <i class="fas fa-folder mr-1"></i> Category
                        </label>
                        <select name="category" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                            <option value="all" <?= $categoryFilter === 'all' ? 'selected' : '' ?>>All Categories</option>
                            <option value="study_guide" <?= $categoryFilter === 'study_guide' ? 'selected' : '' ?>>Study Guides</option>
                            <option value="reference" <?= $categoryFilter === 'reference' ? 'selected' : '' ?>>Reference</option>
                            <option value="worksheet" <?= $categoryFilter === 'worksheet' ? 'selected' : '' ?>>Worksheets</option>
                            <option value="notes" <?= $categoryFilter === 'notes' ? 'selected' : '' ?>>Notes</option>
                            <option value="lesson_plan" <?= $categoryFilter === 'lesson_plan' ? 'selected' : '' ?>>Lesson Plans</option>
                            <option value="answer_key" <?= $categoryFilter === 'answer_key' ? 'selected' : '' ?>>Answer Keys</option>
                            <option value="teaching_guide" <?= $categoryFilter === 'teaching_guide' ? 'selected' : '' ?>>Teaching Guides</option>
                            <option value="other" <?= $categoryFilter === 'other' ? 'selected' : '' ?>>Other</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-2">
                            <i class="fas fa-book mr-1"></i> Course
                        </label>
                        <select name="course" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-gold focus:border-transparent">
                            <option value="all" <?= $courseFilter === 'all' ? 'selected' : '' ?>>All Courses</option>
                            <?php foreach ($courses as $course): ?>
                            <option value="<?= $course['id'] ?>" <?= $courseFilter == $course['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($course['course_name']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="md:col-span-4 flex gap-3">
                        <button type="submit" class="bg-navy text-white px-6 py-2 rounded-lg hover:bg-opacity-90 transition">
                            <i class="fas fa-filter mr-2"></i>Apply Filters
                        </button>
                        <a href="course_management.php" class="bg-gray-200 text-gray-700 px-6 py-2 rounded-lg hover:bg-gray-300 transition">
                            <i class="fas fa-times mr-2"></i>Clear
                        </a>
                        <button type="button" onclick="toggleBulkSelect()" class="bg-white border-2 border-navy text-navy px-6 py-2 rounded-lg hover:bg-gray-50 transition ml-auto">
                            <i class="fas fa-check-square mr-2"></i>Bulk Actions
                        </button>
                    </div>
                </form>
            </div>

            <!-- Content List -->
            <div class="bg-white rounded-xl shadow-lg p-6">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-bold text-navy">
                        <i class="fas fa-list mr-2"></i>Content Materials 
                        <span class="text-gray-500 text-base font-normal">(<?= count($materials) ?> items)</span>
                    </h2>
                </div>

                <div id="contentContainer" class="space-y-4">
                    <?php if (empty($materials)): ?>
                        <div class="text-center py-12">
                            <i class="fas fa-inbox text-gray-300 text-6xl mb-4"></i>
                            <p class="text-gray-500 text-lg">No content found matching your filters.</p>
                            <button onclick="window.location.href='course_management.php'" class="mt-4 bg-navy text-white px-6 py-2 rounded-lg hover:bg-opacity-90">
                                Clear Filters
                            </button>
                        </div>
                    <?php else: ?>
                        <?php foreach ($materials as $material): 
                            $statusColors = [
                                'published' => 'bg-green-100 text-green-800',
                                'draft' => 'bg-yellow-100 text-yellow-800',
                                'archived' => 'bg-red-100 text-red-800'
                            ];
                            $statusColor = $statusColors[$material['status']] ?? 'bg-gray-100 text-gray-800';
                            $fileIcon = $fileTypeIcons[strtoupper($material['file_type'])] ?? 'fa-file';
                        ?>
                        <div class="content-item flex items-center justify-between p-4 border border-gray-200 rounded-lg hover:shadow-md transition" data-material-id="<?= $material['id'] ?>">
                            <div class="flex items-center flex-1">
                                <div class="checkbox-wrapper mr-4 hidden">
                                    <input type="checkbox" class="material-checkbox w-5 h-5 cursor-pointer" value="<?= $material['id'] ?>" onchange="updateBulkActions()">
                                </div>
                                <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center mr-4 flex-shrink-0">
                                    <i class="fas <?= $fileIcon ?> text-blue-600 text-xl"></i>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <h3 class="font-medium text-navy mb-1 truncate"><?= htmlspecialchars($material['title']) ?></h3>
                                    <p class="text-sm text-gray-600 mb-2">
                                        <i class="fas fa-user text-xs mr-1"></i> <?= htmlspecialchars($material['uploader_name']) ?> • 
                                        <i class="fas fa-book text-xs mr-1"></i> <?= htmlspecialchars($material['course_name']) ?> • 
                                        <i class="fas fa-calendar text-xs mr-1"></i> <?= date('M d, Y', strtotime($material['created_at'])) ?>
                                    </p>
                                    <div class="flex flex-wrap gap-2">
                                        <span class="text-xs bg-blue-50 text-blue-700 px-2 py-1 rounded">
                                            <i class="fas fa-tag mr-1"></i><?= ucwords(str_replace('_', ' ', $material['category'])) ?>
                                        </span>
                                        <span class="text-xs bg-purple-50 text-purple-700 px-2 py-1 rounded">
                                            <i class="fas fa-users mr-1"></i><?= ucfirst($material['target_audience']) ?>
                                        </span>
                                        <span class="text-xs bg-gray-100 text-gray-700 px-2 py-1 rounded">
                                            <i class="fas fa-download mr-1"></i><?= $material['download_count'] ?> downloads
                                        </span>
                                        <span class="text-xs bg-gray-100 text-gray-700 px-2 py-1 rounded">
                                            <i class="fas fa-file mr-1"></i><?= strtoupper($material['file_type']) ?>
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div class="flex items-center space-x-3 ml-4 flex-shrink-0">
                                <span class="status-badge <?= $statusColor ?>">
                                    <?= ucfirst($material['status']) ?>
                                </span>
                                <?php if ($material['status'] === 'draft'): ?>
                                    <button onclick="approveContent(<?= $material['id'] ?>)" 
                                            class="text-green-600 hover:text-green-800 font-medium px-3 py-1 border border-green-600 rounded hover:bg-green-50 transition"
                                            title="Approve content">
                                        <i class="fas fa-check mr-1"></i>Approve
                                    </button>
                                    <button onclick="openRejectModal(<?= $material['id'] ?>)" 
                                            class="text-red-600 hover:text-red-800 font-medium px-3 py-1 border border-red-600 rounded hover:bg-red-50 transition"
                                            title="Reject content">
                                        <i class="fas fa-times mr-1"></i>Reject
                                    </button>
                                <?php endif; ?>
                                <button onclick="editContent(<?= $material['id'] ?>)" 
                                        class="text-blue-600 hover:text-blue-800 font-medium"
                                        title="Edit content">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <button onclick="viewContent(<?= $material['id'] ?>)" 
                                        class="text-purple-600 hover:text-purple-800 font-medium"
                                        title="View details">
                                    <i class="fas fa-eye"></i>
                                </button>
                                <button onclick="deleteContent(<?= $material['id'] ?>)" 
                                        class="text-red-600 hover:text-red-800 font-medium"
                                        title="Delete content">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <!-- Bulk Actions Bar -->
    <div class="bulk-actions-bar" id="bulkActionsBar">
        <div class="container mx-auto px-6 flex items-center justify-between">
            <div class="flex items-center">
                <i class="fas fa-check-square mr-3 text-xl"></i>
                <span class="text-lg"><span id="selectedCount">0</span> items selected</span>
            </div>
            <div class="flex gap-3">
                <button onclick="bulkApprove()" class="bg-green-500 text-white px-4 py-2 rounded-lg hover:bg-green-600 transition">
                    <i class="fas fa-check mr-2"></i>Approve Selected
                </button>
                <button onclick="openBulkRejectModal()" class="bg-red-500 text-white px-4 py-2 rounded-lg hover:bg-red-600 transition">
                    <i class="fas fa-times mr-2"></i>Reject Selected
                </button>
                <button onclick="cancelBulkSelect()" class="bg-gray-500 text-white px-4 py-2 rounded-lg hover:bg-gray-600 transition">
                    <i class="fas fa-times-circle mr-2"></i>Cancel
                </button>
            </div>
        </div>
    </div>

    <!-- Reject Modal -->
    <div class="modal" id="rejectModal">
        <div class="modal-content">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-2xl font-bold text-navy">
                    <i class="fas fa-exclamation-triangle text-red-500 mr-2"></i>Reject Content
                </h2>
                <button onclick="closeRejectModal()" class="text-gray-500 hover:text-gray-700">
                    <i class="fas fa-times text-2xl"></i>
                </button>
            </div>
            <p class="text-gray-600 mb-4">Please provide a reason for rejecting this content. This will be logged in the system.</p>
            <textarea id="rejectReason" rows="4" 
                      class="w-full border border-gray-300 rounded-lg p-3 focus:ring-2 focus:ring-gold focus:border-transparent" 
                      placeholder="Enter rejection reason..."></textarea>
            <div class="flex gap-3 mt-6">
                <button onclick="confirmReject()" class="flex-1 bg-red-600 text-white py-3 rounded-lg hover:bg-red-700 transition font-medium">
                    <i class="fas fa-times-circle mr-2"></i>Confirm Rejection
                </button>
                <button onclick="closeRejectModal()" class="flex-1 bg-gray-200 text-gray-700 py-3 rounded-lg hover:bg-gray-300 transition font-medium">
                    <i class="fas fa-ban mr-2"></i>Cancel
                </button>
            </div>
        </div>
    </div>

    <script>
        // Sidebar toggle
        const menuButton = document.getElementById('menuButton');
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('overlay');
        const closeSidebar = document.getElementById('closeSidebar');

        menuButton?.addEventListener('click', () => {
            sidebar.classList.add('active');
            overlay.classList.add('active');
        });
        
        overlay?.addEventListener('click', () => {
            sidebar.classList.remove('active');
            overlay.classList.remove('active');
        });
        
        closeSidebar?.addEventListener('click', () => {
            sidebar.classList.remove('active');
            overlay.classList.remove('active');
        });

        let currentMaterialId = null;
        let selectedMaterials = [];
        let bulkSelectMode = false;

        // Show loading overlay
        function showLoading() {
            document.getElementById('loadingOverlay').classList.add('active');
        }

        // Hide loading overlay
        function hideLoading() {
            document.getElementById('loadingOverlay').classList.remove('active');
        }

        // Approve content
        function approveContent(materialId) {
            if (confirm('Are you sure you want to approve this content?')) {
                showLoading();
                performAction('approve', materialId);
            }
        }

        // Open reject modal
        function openRejectModal(materialId) {
            currentMaterialId = materialId;
            document.getElementById('rejectModal').classList.add('active');
            document.getElementById('rejectReason').focus();
        }

        // Close reject modal
        function closeRejectModal() {
            document.getElementById('rejectModal').classList.remove('active');
            document.getElementById('rejectReason').value = '';
            currentMaterialId = null;
        }

        // Confirm reject
        function confirmReject() {
            const reason = document.getElementById('rejectReason').value.trim();
            if (!reason) {
                alert('Please provide a reason for rejection');
                return;
            }

            showLoading();
            if (currentMaterialId === 'bulk') {
                const formData = new FormData();
                formData.append('action', 'bulk_reject');
                formData.append('material_ids', JSON.stringify(selectedMaterials));
                formData.append('reason', reason);

                fetch('content_approval_handler.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    hideLoading();
                    if (data.success) {
                        showNotification(data.message, 'success');
                        setTimeout(() => location.reload(), 1500);
                    } else {
                        showNotification(data.message, 'error');
                    }
                })
                .catch(error => {
                    hideLoading();
                    showNotification('An error occurred. Please try again.', 'error');
                    console.error('Error:', error);
                });
            } else {
                performAction('reject', currentMaterialId, {reason: reason});
            }
            closeRejectModal();
        }

        // Delete content
        function deleteContent(materialId) {
            if (confirm('Are you sure you want to delete this content? This action cannot be undone.')) {
                showLoading();
                performAction('delete', materialId);
            }
        }

        // Edit content
        function editContent(materialId) {
            window.location.href = `edit_content.php?id=${materialId}`;
        }

        // View content details
        function viewContent(materialId) {
            window.location.href = `view_content.php?id=${materialId}`;
        }

        // Perform AJAX action
        function performAction(action, materialId, additionalData = {}) {
            const formData = new FormData();
            formData.append('action', action);
            formData.append('material_id', materialId);
            
            for (let key in additionalData) {
                formData.append(key, additionalData[key]);
            }

            fetch('content_approval_handler.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                hideLoading();
                if (data.success) {
                    showNotification(data.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showNotification(data.message, 'error');
                }
            })
            .catch(error => {
                hideLoading();
                showNotification('An error occurred. Please try again.', 'error');
                console.error('Error:', error);
            });
        }

        // Show notification
        function showNotification(message, type) {
            const notification = document.createElement('div');
            const bgColor = type === 'success' ? 'bg-green-500' : 'bg-red-500';
            const icon = type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle';
            
            notification.className = `fixed top-4 right-4 px-6 py-3 rounded-lg shadow-lg text-white ${bgColor} z-50 flex items-center gap-2 animate-slide-in`;
            notification.innerHTML = `<i class="fas ${icon}"></i><span>${message}</span>`;
            document.body.appendChild(notification);
            
            setTimeout(() => {
                notification.style.opacity = '0';
                notification.style.transform = 'translateX(100%)';
                setTimeout(() => notification.remove(), 300);
            }, 3000);
        }

        // Filter by course
        function filterByCourse(courseId) {
            window.location.href = `?course=${courseId}`;
        }

        // Toggle bulk select mode
        function toggleBulkSelect() {
            bulkSelectMode = !bulkSelectMode;
            const checkboxes = document.querySelectorAll('.checkbox-wrapper');
            checkboxes.forEach(cb => {
                if (bulkSelectMode) {
                    cb.classList.remove('hidden');
                } else {
                    cb.classList.add('hidden');
                    cb.querySelector('input').checked = false;
                }
            });
            selectedMaterials = [];
            updateBulkActions();
        }

        // Update bulk actions bar
        function updateBulkActions() {
            const checkboxes = document.querySelectorAll('.material-checkbox:checked');
            selectedMaterials = Array.from(checkboxes).map(cb => parseInt(cb.value));
            
            document.getElementById('selectedCount').textContent = selectedMaterials.length;
            
            if (selectedMaterials.length > 0) {
                document.getElementById('bulkActionsBar').classList.add('active');
            } else {
                document.getElementById('bulkActionsBar').classList.remove('active');
            }
        }

        // Bulk approve
        function bulkApprove() {
            if (selectedMaterials.length === 0) return;
            
            if (confirm(`Are you sure you want to approve ${selectedMaterials.length} items?`)) {
                showLoading();
                const formData = new FormData();
                formData.append('action', 'bulk_approve');
                formData.append('material_ids', JSON.stringify(selectedMaterials));

                fetch('content_approval_handler.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    hideLoading();
                    if (data.success) {
                        showNotification(data.message, 'success');
                        setTimeout(() => location.reload(), 1500);
                    } else {
                        showNotification(data.message, 'error');
                    }
                })
                .catch(error => {
                    hideLoading();
                    showNotification('An error occurred. Please try again.', 'error');
                    console.error('Error:', error);
                });
            }
        }

        // Open bulk reject modal
        function openBulkRejectModal() {
            if (selectedMaterials.length === 0) return;
            currentMaterialId = 'bulk';
            document.getElementById('rejectModal').classList.add('active');
            document.getElementById('rejectReason').focus();
        }

        // Cancel bulk select
        function cancelBulkSelect() {
            toggleBulkSelect();
        }

        // Export content
        function exportContent() {
            showLoading();
            const params = new URLSearchParams(window.location.search);
            window.location.href = 'export_content.php?' + params.toString();
            setTimeout(hideLoading, 2000);
        }

        // Keyboard shortcuts
        document.addEventListener('keydown', function(e) {
            // Escape key closes modals
            if (e.key === 'Escape') {
                closeRejectModal();
            }
        });
    </script>
</body>
</html>