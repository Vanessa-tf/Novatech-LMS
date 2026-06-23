<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Set timezone
date_default_timezone_set('Africa/Johannesburg');

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_schedule'])) {
        // Add new schedule
        $course_id = $_POST['course_id'];
        $course_name = $_POST['course_name'];
        $day_of_week = $_POST['day_of_week'];
        $start_time = $_POST['start_time'];
        $end_time = $_POST['end_time'];
        $teams_link = $_POST['teams_link'];
        
        try {
            $stmt = $pdo->prepare("
                INSERT INTO schedules (course_id, course_name, day_of_week, start_time, end_time, event_type, teams_link, created_at, updated_at)
                VALUES (:course_id, :course_name, :day_of_week, :start_time, :end_time, 'lecture', :teams_link, NOW(), NOW())
            ");
            $stmt->execute([
                'course_id' => $course_id,
                'course_name' => $course_name,
                'day_of_week' => $day_of_week,
                'start_time' => $start_time,
                'end_time' => $end_time,
                'teams_link' => $teams_link
            ]);
            $success_message = "Schedule added successfully!";
        } catch (PDOException $e) {
            $error_message = "Error adding schedule: " . $e->getMessage();
        }
    }
    
    if (isset($_POST['update_schedule'])) {
        // Update existing schedule
        $schedule_id = $_POST['schedule_id'];
        $day_of_week = $_POST['day_of_week'];
        $start_time = $_POST['start_time'];
        $end_time = $_POST['end_time'];
        $teams_link = $_POST['teams_link'];
        
        try {
            $stmt = $pdo->prepare("
                UPDATE schedules 
                SET day_of_week = :day_of_week, start_time = :start_time, end_time = :end_time, 
                    teams_link = :teams_link, updated_at = NOW()
                WHERE id = :schedule_id
            ");
            $stmt->execute([
                'day_of_week' => $day_of_week,
                'start_time' => $start_time,
                'end_time' => $end_time,
                'teams_link' => $teams_link,
                'schedule_id' => $schedule_id
            ]);
            $success_message = "Schedule updated successfully!";
        } catch (PDOException $e) {
            $error_message = "Error updating schedule: " . $e->getMessage();
        }
    }
    
    if (isset($_POST['delete_schedule'])) {
        // Delete schedule
        $schedule_id = $_POST['schedule_id'];
        
        try {
            $stmt = $pdo->prepare("DELETE FROM schedules WHERE id = :schedule_id");
            $stmt->execute(['schedule_id' => $schedule_id]);
            $success_message = "Schedule deleted successfully!";
        } catch (PDOException $e) {
            $error_message = "Error deleting schedule: " . $e->getMessage();
        }
    }
    
    if (isset($_POST['reset_timetable'])) {
        // Reset entire timetable
        try {
            $stmt = $pdo->prepare("DELETE FROM schedules WHERE event_type = 'lecture'");
            $stmt->execute();
            $success_message = "Timetable reset successfully! All lectures have been removed.";
        } catch (PDOException $e) {
            $error_message = "Error resetting timetable: " . $e->getMessage();
        }
    }
    
    if (isset($_POST['generate_timetable'])) {
        // Generate automatic timetable
        include(__DIR__ . "/includes/Teacher-Student-Timetable.php");
        $result = generateLectureTimetables();
        if ($result['success']) {
            $success_message = $result['message'];
        } else {
            $error_message = $result['message'];
        }
    }
}

// Fetch all courses
$courses = [];
try {
    $stmt = $pdo->prepare("SELECT id, course_name FROM courses ORDER BY course_name");
    $stmt->execute();
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching courses: " . $e->getMessage());
}

// Fetch all schedules
$schedules = [];
try {
    $stmt = $pdo->prepare("
        SELECT s.*, COUNT(DISTINCT sta.student_id) as student_count, 
               GROUP_CONCAT(DISTINCT u.first_name, ' ', u.last_name) as teachers
        FROM schedules s
        LEFT JOIN student_teacher_assignments sta ON s.course_id = sta.course_id
        LEFT JOIN users u ON sta.teacher_id = u.id
        WHERE s.event_type = 'lecture'
        GROUP BY s.id
        ORDER BY FIELD(s.day_of_week, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'), s.start_time
    ");
    $stmt->execute();
    $schedules = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching schedules: " . $e->getMessage());
}

// Function to get pastel color for course
function getCourseColor($course_name) {
    $colors = [
        'Mathematics' => 'pastel-blue',
        'CAT' => 'pastel-green', 
        'English' => 'pastel-yellow',
        'Physical Science' => 'pastel-red'
    ];
    return $colors[$course_name] ?? 'bg-gray-100';
}

// Function to get border color for course
function getCourseBorderColor($course_name) {
    $colors = [
        'Mathematics' => 'border-blue-300',
        'CAT' => 'border-green-300',
        'English' => 'border-yellow-300',
        'Physical Science' => 'border-red-300'
    ];
    return $colors[$course_name] ?? 'border-gray-300';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Master Timetable - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --navy: #1e3a6c;
            --gold: #fbbf24;
            --beige: #f5f5dc;
            --pastel-blue: #dbeafe;
            --pastel-green: #dcfce7;
            --pastel-yellow: #fef9c3;
            --pastel-red: #fee2e2;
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
            backdrop-filter: blur(10px);
        }
        .dashboard-card:hover { 
            transform: translateY(-5px); 
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15); 
        }
        .sidebar { transition: all 0.3s ease; }
        .stat-card {
            background: linear-gradient(135deg, rgba(255,255,255,0.1), rgba(255,255,255,0.05));
            border: 1px solid rgba(255,255,255,0.1);
            backdrop-filter: blur(10px);
        }
        .timetable-cell { min-height: 120px; border: 1px solid #e5e7eb; padding: 0.5rem; font-size: 0.75rem; }
        .timetable-header { background-color: var(--navy); color: white; }
        .pastel-blue { background-color: var(--pastel-blue); border-color: #93c5fd; }
        .pastel-green { background-color: var(--pastel-green); border-color: #86efac; }
        .pastel-yellow { background-color: var(--pastel-yellow); border-color: #fde047; }
        .pastel-red { background-color: var(--pastel-red); border-color: #fca5a5; }
        .schedule-item { margin-bottom: 0.25rem; padding: 0.5rem; border-radius: 0.5rem; border-left: 4px solid; font-size: 0.7rem; }
        .active-nav-item {
            background-color: var(--gold) !important;
            color: var(--navy) !important;
        }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
    </style>
</head>
<body class="bg-beige">
    <!-- Overlay for mobile sidebar -->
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
            
            <!-- Admin Profile -->
            <div class="mb-8 p-4 bg-white bg-opacity-10 rounded-lg">
                <div class="flex items-center">
                    <div class="w-12 h-12 bg-gold rounded-full flex items-center justify-center mr-3">
                        <span class="text-navy font-bold">AD</span>
                    </div>
                    <div>
                        <h3 class="font-semibold">Admin Panel</h3>
                        <p class="text-sm mt-1 text-gold">System Administrator</p>
                    </div>
                </div>
            </div>
            
            <!-- ADMIN SIDEBAR NAVIGATION -->
            <nav>
                <ul class="space-y-2">
                   <li><a href="admin_dashboard.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('dashboard', this)"><i class="fas fa-tachometer-alt mr-3"></i> Dashboard</a></li>
                    <li><a href="user_management.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('users', this)"><i class="fas fa-users mr-3"></i> User Management</a></li>
					<li><a href="master-timetable.php" class="flex items-center p-2 rounded-lg active-nav-item"><i class="fas fa-calendar-alt mr-3"></i> Master Timetable</a></li>
                    <li><a href="courseContent_admin.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('courses', this)"><i class="fas fa-book mr-3"></i> Course & Content</a></li>
                    <li><a href="package_management.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('packages', this)"><i class="fas fa-box mr-3"></i> Package Management</a></li>
					<li><a href="admin_support_cases.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('support', this)"><i class="fas fa-headset mr-3"></i> Support Cases</a></li>
					<li><a href="admin_communications.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('communications', this)"><i class="fas fa-envelope mr-3"></i> NovaTechMail</a></li>
                    <li><a href="admin_analytics.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('analytics', this)"><i class="fas fa-chart-line mr-3"></i> Analytics & Reports</a></li>
                    <li><a href="admin_announcements.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10" onclick="showSection('announcements', this)"><i class="fas fa-bullhorn mr-3"></i> Announcements</a></li>
                    <li><a href="admin_settings.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10"><i class="fas fa-cog mr-3"></i> Settings</a></li>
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
                        <i class="fas fa-bars"></i>
                    </button>
                    <h1 class="text-xl font-bold text-navy">Master Timetable Management</h1>
                    <div class="flex items-center space-x-4">
                        <!-- Notifications -->
                        <div class="relative">
                            <button class="text-navy">
                                <i class="fas fa-bell"></i>
                                <span class="absolute top-[-5px] right-[-5px] w-3 h-3 bg-red-500 rounded-full"></span>
                            </button>
                        </div>
                        <!-- Admin Profile -->
                        <div class="hidden md:block">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                    <span class="text-navy font-bold text-sm">AD</span>
                                </div>
                                <span class="text-navy">System Admin</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Content -->
        <main class="container mx-auto px-6 py-4">
            <!-- Alert Messages -->
            <?php if (isset($success_message)): ?>
                <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
                    <?php echo htmlspecialchars($success_message); ?>
                </div>
            <?php endif; ?>
            
            <?php if (isset($error_message)): ?>
                <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                    <?php echo htmlspecialchars($error_message); ?>
                </div>
            <?php endif; ?>

            <!-- Control Panel -->
            <div class="grid grid-cols-1 lg:grid-cols-4 gap-6 mb-6">
                <!-- Add Schedule Form -->
                <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card">
                    <h3 class="text-lg font-bold text-navy mb-4">Add New Lecture</h3>
                    <form method="POST" class="space-y-3">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Course</label>
                            <select name="course_id" required class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                                <option value="">Select Course</option>
                                <?php foreach ($courses as $course): ?>
                                    <option value="<?php echo $course['id']; ?>"><?php echo htmlspecialchars($course['course_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="hidden" name="course_name" id="course_name_input">
                        </div>
                        
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Day of Week</label>
                            <select name="day_of_week" required class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                                <option value="">Select Day</option>
                                <option value="Monday">Monday</option>
                                <option value="Tuesday">Tuesday</option>
                                <option value="Wednesday">Wednesday</option>
                                <option value="Thursday">Thursday</option>
                                <option value="Friday">Friday</option>
                            </select>
                        </div>
                        
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Start Time</label>
                                <input type="time" name="start_time" required 
                                       class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">End Time</label>
                                <input type="time" name="end_time" required 
                                       class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                            </div>
                        </div>
                        
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Teams Link</label>
                            <input type="url" name="teams_link" placeholder="https://teams.microsoft.com/..." 
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                        </div>
                        
                        <button type="submit" name="add_schedule" 
                                class="w-full bg-gold text-navy py-2 px-4 rounded-md hover:bg-yellow-500 transition font-medium">
                            <i class="fas fa-plus mr-2"></i> Add Lecture
                        </button>
                    </form>
                </div>

                <!-- Timetable Actions -->
                <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card">
                    <h3 class="text-lg font-bold text-navy mb-4">Timetable Actions</h3>
                    <div class="space-y-3">
                        <form method="POST" class="space-y-3">
                            <button type="submit" name="generate_timetable" 
                                    class="w-full bg-blue-600 text-white py-2 px-4 rounded-md hover:bg-blue-700 transition font-medium">
                                <i class="fas fa-magic mr-2"></i> Generate Auto Timetable
                            </button>
                            
                         
                        </form>
                        
                        <div class="bg-yellow-50 border border-yellow-200 rounded-md p-3">
                            <h4 class="font-semibold text-yellow-800 text-sm mb-1">Color Legend</h4>
                            <div class="space-y-1 text-xs">
                                <div class="flex items-center">
                                    <div class="w-3 h-3 bg-blue-100 border border-blue-300 rounded mr-2"></div>
                                    <span class="text-gray-600">Mathematics</span>
                                </div>
                                <div class="flex items-center">
                                    <div class="w-3 h-3 bg-green-100 border border-green-300 rounded mr-2"></div>
                                    <span class="text-gray-600">CAT</span>
                                </div>
                                <div class="flex items-center">
                                    <div class="w-3 h-3 bg-yellow-100 border border-yellow-300 rounded mr-2"></div>
                                    <span class="text-gray-600">English</span>
                                </div>
                                <div class="flex items-center">
                                    <div class="w-3 h-3 bg-red-100 border border-red-300 rounded mr-2"></div>
                                    <span class="text-gray-600">Physical Science</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Statistics -->
                <div class="lg:col-span-2 bg-white rounded-xl shadow-lg p-4 dashboard-card">
                    <h3 class="text-lg font-bold text-navy mb-4">Timetable Statistics</h3>
                    <div class="grid grid-cols-2 gap-4">
                        <div class="bg-blue-50 p-4 rounded-lg">
                            <div class="text-2xl font-bold text-blue-600"><?php echo count($schedules); ?></div>
                            <div class="text-sm text-blue-800">Total Lectures</div>
                        </div>
                        <div class="bg-green-50 p-4 rounded-lg">
                            <div class="text-2xl font-bold text-green-600"><?php echo count($courses); ?></div>
                            <div class="text-sm text-green-800">Active Courses</div>
                        </div>
                        <div class="bg-yellow-50 p-4 rounded-lg">
                            <?php
                            $lectures_per_course = [];
                            foreach ($schedules as $schedule) {
                                $course = $schedule['course_name'];
                                $lectures_per_course[$course] = ($lectures_per_course[$course] ?? 0) + 1;
                            }
                            ?>
                            <div class="text-2xl font-bold text-yellow-600"><?php echo max($lectures_per_course) ?? 0; ?></div>
                            <div class="text-sm text-yellow-800">Max Lectures/Course</div>
                        </div>
                        <div class="bg-red-50 p-4 rounded-lg">
                            <div class="text-2xl font-bold text-red-600">5</div>
                            <div class="text-sm text-red-800">Days Scheduled</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Master Timetable -->
            <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card mb-6">
                <div class="flex justify-between items-center mb-4">
                    <h2 class="text-xl font-bold text-navy">Master Timetable - All Subjects</h2>
                    <div class="text-sm text-gray-600">
                        Total: <?php echo count($schedules); ?> lectures scheduled
                    </div>
                </div>
                
                <?php if (empty($schedules)): ?>
                    <div class="text-center py-8">
                        <i class="fas fa-calendar-times text-4xl text-gray-400 mb-4"></i>
                        <p class="text-gray-600">No lectures scheduled yet.</p>
                        <p class="text-sm text-gray-500 mt-2">Use the "Generate Auto Timetable" button to create a schedule automatically.</p>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="w-full border-collapse border border-gray-200">
                            <thead>
                                <tr class="timetable-header">
                                    <th class="timetable-cell text-center py-2">Time</th>
                                    <th class="timetable-cell text-center">Monday</th>
                                    <th class="timetable-cell text-center">Tuesday</th>
                                    <th class="timetable-cell text-center">Wednesday</th>
                                    <th class="timetable-cell text-center">Thursday</th>
                                    <th class="timetable-cell text-center">Friday</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $time_slots = [
                                    '08:00' => '08:00 - 09:30',
                                    '09:00' => '09:00 - 10:30',
                                    '10:00' => '10:00 - 11:30', 
                                    '11:00' => '11:00 - 12:30',
                                    '13:00' => '13:00 - 14:30',
                                    '14:00' => '14:00 - 15:30'
                                ];
                                $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
                                
                                foreach ($time_slots as $start_time => $time_range): ?>
                                <tr>
                                    <td class="timetable-cell border-r text-center font-semibold bg-gray-50"><?php echo $time_range; ?></td>
                                    <?php foreach ($days as $day): ?>
                                        <td class="timetable-cell">
                                            <?php foreach ($schedules as $schedule): ?>
                                                <?php if ($schedule['day_of_week'] == $day && date('H:i', strtotime($schedule['start_time'])) == $start_time): ?>
                                                    <?php
                                                    $color_class = getCourseColor($schedule['course_name']);
                                                    $border_class = getCourseBorderColor($schedule['course_name']);
                                                    ?>
                                                    <div class="schedule-item <?php echo $color_class; ?> <?php echo $border_class; ?> relative group">
                                                        <div class="flex justify-between items-start mb-1">
                                                            <strong class="text-xs"><?php echo htmlspecialchars($schedule['course_name']); ?></strong>
                                                            <div class="opacity-0 group-hover:opacity-100 transition-opacity">
                                                                <button onclick="openEditModal(<?php echo htmlspecialchars(json_encode($schedule)); ?>)" 
                                                                        class="text-xs bg-white p-1 rounded border hover:bg-gray-50">
                                                                    <i class="fas fa-edit text-blue-600"></i>
                                                                </button>
                                                            </div>
                                                        </div>
                                                        <div class="text-xs space-y-1">
                                                            <div class="font-medium">LECTURE</div>
                                                            <div><?php echo $schedule['student_count'] ?? 0; ?> students</div>
                                                            <?php if ($schedule['teachers']): ?>
                                                                <div class="truncate" title="<?php echo htmlspecialchars($schedule['teachers']); ?>">
                                                                    <?php echo htmlspecialchars($schedule['teachers']); ?>
                                                                </div>
                                                            <?php endif; ?>
                                                            <?php if (!empty($schedule['teams_link'])): ?>
                                                                <a href="<?php echo htmlspecialchars($schedule['teams_link']); ?>" 
                                                                   class="inline-flex items-center text-xs  px-1 py-0.5 hover:bg-opacity-80 transition" 
                                                                   target="_blank">
                                                                    <i class="fas fa-video mr-1"></i> Join Teams
                                                                </a>
                                                            <?php endif; ?>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Schedule List for Editing -->
            <div class="bg-white rounded-xl shadow-lg p-4 dashboard-card">
                <h2 class="text-xl font-bold text-navy mb-4">All Scheduled Lectures</h2>
                <?php if (empty($schedules)): ?>
                    <p class="text-gray-600 text-center py-4">No lectures scheduled.</p>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="w-full border-collapse">
                            <thead>
                                <tr class="bg-gray-50">
                                    <th class="px-4 py-2 text-left text-sm font-semibold text-gray-700">Course</th>
                                    <th class="px-4 py-2 text-left text-sm font-semibold text-gray-700">Day</th>
                                    <th class="px-4 py-2 text-left text-sm font-semibold text-gray-700">Time</th>
                                    <th class="px-4 py-2 text-left text-sm font-semibold text-gray-700">Students</th>
                                    <th class="px-4 py-2 text-left text-sm font-semibold text-gray-700">Teams Link</th>
                                    <th class="px-4 py-2 text-left text-sm font-semibold text-gray-700">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($schedules as $schedule): ?>
                                    <tr class="border-b hover:bg-gray-50">
                                        <td class="px-4 py-3">
                                            <span class="inline-flex items-center px-2 py-1 rounded-full text-xs font-medium 
                                                <?php echo getCourseColor($schedule['course_name']); ?> 
                                                <?php echo getCourseBorderColor($schedule['course_name']); ?>">
                                                <?php echo htmlspecialchars($schedule['course_name']); ?>
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-sm"><?php echo htmlspecialchars($schedule['day_of_week']); ?></td>
                                        <td class="px-4 py-3 text-sm">
                                            <?php echo date('h:i A', strtotime($schedule['start_time'])) . ' - ' . date('h:i A', strtotime($schedule['end_time'])); ?>
                                        </td>
                                        <td class="px-4 py-3 text-sm"><?php echo $schedule['student_count'] ?? 0; ?></td>
                                        <td class="px-4 py-3 text-sm">
                                            <?php if (!empty($schedule['teams_link'])): ?>
                                                <a href="<?php echo htmlspecialchars($schedule['teams_link']); ?>" 
                                                   target="_blank" class="text-blue-600 hover:text-blue-800 text-xs">
                                                    <i class="fas fa-external-link-alt mr-1"></i> Join
                                                </a>
                                            <?php else: ?>
                                                <span class="text-gray-400 text-xs">No link</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-4 py-3">
                                            <div class="flex space-x-2">
                                                <button onclick="openEditModal(<?php echo htmlspecialchars(json_encode($schedule)); ?>)" 
                                                        class="text-blue-600 hover:text-blue-800 text-sm">
                                                    <i class="fas fa-edit"></i> Edit
                                                </button>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="schedule_id" value="<?php echo $schedule['id']; ?>">
                                                    <button type="submit" name="delete_schedule" 
                                                            onclick="return confirm('Are you sure you want to delete this lecture?')"
                                                            class="text-red-600 hover:text-red-800 text-sm">
                                                        <i class="fas fa-trash"></i> Delete
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <!-- Edit Modal -->
    <div id="editModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center hidden z-50">
        <div class="bg-white rounded-lg p-6 w-full max-w-md">
            <h3 class="text-lg font-bold text-navy mb-4">Edit Lecture Schedule</h3>
            <form method="POST" id="editForm">
                <input type="hidden" name="schedule_id" id="edit_schedule_id">
                
                <div class="space-y-3">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Course</label>
                        <input type="text" id="edit_course_name" readonly 
                               class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-50">
                    </div>
                    
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Day of Week</label>
                        <select name="day_of_week" id="edit_day_of_week" required 
                                class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                            <option value="Monday">Monday</option>
                            <option value="Tuesday">Tuesday</option>
                            <option value="Wednesday">Wednesday</option>
                            <option value="Thursday">Thursday</option>
                            <option value="Friday">Friday</option>
                        </select>
                    </div>
                    
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Start Time</label>
                            <input type="time" name="start_time" id="edit_start_time" required 
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">End Time</label>
                            <input type="time" name="end_time" id="edit_end_time" required 
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                        </div>
                    </div>
                    
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Teams Link</label>
                        <input type="url" name="teams_link" id="edit_teams_link" 
                               placeholder="https://teams.microsoft.com/..."
                               class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-gold">
                    </div>
                </div>
                
                <div class="flex justify-end space-x-3 mt-6">
                    <button type="button" onclick="closeEditModal()" 
                            class="px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50 transition">
                        Cancel
                    </button>
                    <button type="submit" name="update_schedule" 
                            class="px-4 py-2 bg-gold text-navy rounded-md hover:bg-yellow-500 transition font-medium">
                        Update Schedule
                    </button>
                </div>
            </form>
        </div>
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
            
            overlay.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
            
            closeSidebar.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
        }

        // Course name auto-fill
        document.querySelector('select[name="course_id"]').addEventListener('change', function() {
            const selectedOption = this.options[this.selectedIndex];
            document.getElementById('course_name_input').value = selectedOption.text;
        });

        // Edit modal functions
        function openEditModal(schedule) {
            document.getElementById('edit_schedule_id').value = schedule.id;
            document.getElementById('edit_course_name').value = schedule.course_name;
            document.getElementById('edit_day_of_week').value = schedule.day_of_week;
            document.getElementById('edit_start_time').value = schedule.start_time;
            document.getElementById('edit_end_time').value = schedule.end_time;
            document.getElementById('edit_teams_link').value = schedule.teams_link || '';
            
            document.getElementById('editModal').classList.remove('hidden');
        }

        function closeEditModal() {
            document.getElementById('editModal').classList.add('hidden');
        }

        // Close modal when clicking outside
        document.getElementById('editModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeEditModal();
            }
        });
    </script>
</body>
</html>