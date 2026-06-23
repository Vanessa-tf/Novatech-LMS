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
    $stmt = $pdo->prepare("SELECT first_name, package_selected FROM students WHERE id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        session_destroy();
        header("Location: login.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching student: " . $e->getMessage());
    session_destroy();
    header("Location: login.php");
    exit;
}

// Get user's initials for avatar
$username = htmlspecialchars($user['first_name']);
$initials = strtoupper(substr($username, 0, 2));
$package = $user['package_selected'] ?? 'Basic';

// Check if student has Premium package for tutor support
if ($package !== 'Premium') {
    $_SESSION['error'] = "Tutor services are only available for Premium package students.";
    header("Location: my-courses.php");
    exit;
}

// Fetch all tutor requests for the student
$tutor_requests = [];
try {
    $stmt = $pdo->prepare("
        SELECT tr.*, c.course_name, u.first_name as tutor_first_name, u.last_name as tutor_last_name, u.email as tutor_email
        FROM tutor_requests tr
        JOIN courses c ON tr.course_id = c.id
        LEFT JOIN users u ON tr.assigned_tutor_id = u.id
        WHERE tr.student_id = :student_id
        ORDER BY tr.created_at DESC
    ");
    $stmt->execute(['student_id' => $user_id]);
    $tutor_requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching tutor requests: " . $e->getMessage());
}

// Define package features for sidebar
$package_features = [
    'Premium' => [
        'subjects' => 4,
        'features' => ['courses', 'past_papers', 'live_lessons', 'progress_tracking', 'mock_exams', 'social_forums', 'tutor_support']
    ]
];
$features = $package_features['Premium']['features'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Tutor Sessions - NovaTech FET College</title>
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
        .status-pending { background-color: #fef3c7; color: #d97706; }
        .status-approved { background-color: #d1fae5; color: #065f46; }
        .status-rejected { background-color: #fee2e2; color: #dc2626; }
        .status-completed { background-color: #dbeafe; color: #1e40af; }
    </style>
</head>
<body class="bg-beige">
    <!-- Main Content -->
    <div>
        <!-- Top Navigation -->
        <header class="bg-white shadow-md">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <a href="my-courses.php" class="text-navy font-semibold">Back to Subjects</a>
                    <h1 class="text-xl font-bold text-navy">My Tutor Sessions</h1>
                    <div class="flex items-center space-x-4">
                        <div class="flex items-center">
                            <div class="w-8 h-8 bg-gold rounded-full flex items-center justify-center mr-2">
                                <span class="text-navy font-bold text-sm"><?php echo $initials; ?></span>
                            </div>
                            <span class="text-navy hidden md:block"><?php echo $username; ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <!-- Tutor Requests Content -->
        <main class="container mx-auto px-6 py-8">
            <?php if (isset($_SESSION['success'])): ?>
                <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6">
                    <?php echo htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?>
                </div>
            <?php endif; ?>

            <?php if (isset($_SESSION['error'])): ?>
                <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6">
                    <?php echo htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?>
                </div>
            <?php endif; ?>

            <!-- Stats Overview -->
            <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-blue-100 text-blue-600 mr-4">
                            <i class="fas fa-clock text-xl"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-600">Total Requests</p>
                            <p class="text-2xl font-bold text-navy"><?php echo count($tutor_requests); ?></p>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-yellow-100 text-yellow-600 mr-4">
                            <i class="fas fa-hourglass-half text-xl"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-600">Pending</p>
                            <p class="text-2xl font-bold text-navy">
                                <?php echo count(array_filter($tutor_requests, function($req) { return $req['status'] === 'pending'; })); ?>
                            </p>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-green-100 text-green-600 mr-4">
                            <i class="fas fa-check text-xl"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-600">Approved</p>
                            <p class="text-2xl font-bold text-navy">
                                <?php echo count(array_filter($tutor_requests, function($req) { return $req['status'] === 'approved'; })); ?>
                            </p>
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-purple-100 text-purple-600 mr-4">
                            <i class="fas fa-video text-xl"></i>
                        </div>
                        <div>
                            <p class="text-sm text-gray-600">Teams Links</p>
                            <p class="text-2xl font-bold text-navy">
                                <?php echo count(array_filter($tutor_requests, function($req) { return !empty($req['teams_link']); })); ?>
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="flex justify-between items-center mb-6">
                <h2 class="text-2xl font-bold text-navy">My Tutor Sessions</h2>
                <a href="request-tutor.php" class="bg-gold text-navy font-bold py-3 px-6 rounded-lg hover:bg-yellow-500 transition flex items-center">
                    <i class="fas fa-plus mr-2"></i>New Tutor Request
                </a>
            </div>

            <!-- Tutor Requests Table -->
            <div class="bg-white rounded-xl shadow-lg overflow-hidden">
                <?php if (empty($tutor_requests)): ?>
                    <div class="p-8 text-center">
                        <i class="fas fa-chalkboard-teacher text-4xl text-gray-400 mb-4"></i>
                        <h3 class="text-lg font-medium text-gray-900 mb-2">No Tutor Requests Yet</h3>
                        <p class="text-gray-500 mb-4">You haven't made any tutor requests yet. Get personalized help from your assigned teachers!</p>
                        <a href="request-tutor.php" class="bg-gold text-navy font-bold py-2 px-6 rounded-lg hover:bg-yellow-500 transition inline-block">
                            Request Your First Tutor Session
                        </a>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Subject & Details</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Assigned Teacher</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Schedule</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <?php foreach ($tutor_requests as $request): ?>
                                <tr class="hover:bg-gray-50">
                                    <td class="px-6 py-4">
                                        <div class="text-sm font-medium text-gray-900">
                                            <?php echo htmlspecialchars($request['course_name']); ?>
                                        </div>
                                        <div class="text-sm text-gray-500 mt-1">
                                            <strong>Topics:</strong> <?php echo htmlspecialchars($request['specific_topics'] ?: 'General help'); ?>
                                        </div>
                                        <div class="text-xs text-gray-400 mt-1">
                                            Requested: <?php echo date('M j, Y g:i A', strtotime($request['created_at'])); ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php if ($request['tutor_first_name']): ?>
                                            <div class="text-sm font-medium text-gray-900">
                                                <?php echo htmlspecialchars($request['tutor_first_name'] . ' ' . $request['tutor_last_name']); ?>
                                            </div>
                                            <div class="text-sm text-gray-500">
                                                <?php echo htmlspecialchars($request['tutor_email']); ?>
                                            </div>
                                            <div class="text-xs text-green-600 mt-1">
                                                <i class="fas fa-check-circle mr-1"></i>Your assigned teacher
                                            </div>
                                        <?php else: ?>
                                            <span class="text-sm text-gray-400">Awaiting teacher assignment</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <span class="px-3 py-1 inline-flex text-sm leading-5 font-semibold rounded-full status-<?php echo $request['status']; ?>">
                                            <?php echo ucfirst($request['status']); ?>
                                        </span>
                                        <?php if ($request['status'] === 'rejected' && $request['notes']): ?>
                                            <div class="text-xs text-gray-500 mt-1 max-w-xs">
                                                <strong>Reason:</strong> <?php echo htmlspecialchars($request['notes']); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php if ($request['status'] === 'approved' && $request['scheduled_day']): ?>
                                            <div class="text-sm font-medium text-gray-900">
                                                <?php echo htmlspecialchars($request['scheduled_day']); ?>
                                            </div>
                                            <div class="text-sm text-gray-500">
                                                <?php echo date('h:i A', strtotime($request['scheduled_start_time'])); ?> - 
                                                <?php echo date('h:i A', strtotime($request['scheduled_end_time'])); ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-sm text-gray-400">Not scheduled</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <?php if ($request['status'] === 'approved' && $request['teams_link']): ?>
                                            <a href="<?php echo htmlspecialchars($request['teams_link']); ?>" 
                                               target="_blank" 
                                               class="bg-blue-600 text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition inline-flex items-center mr-2">
                                                <i class="fas fa-video mr-2"></i>Join Teams
                                            </a>
                                            <?php if ($request['notes']): ?>
                                                <div class="text-xs text-gray-500 mt-1">
                                                    <strong>Teacher Notes:</strong> <?php echo htmlspecialchars($request['notes']); ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php elseif ($request['status'] === 'pending'): ?>
                                            <span class="text-gray-400">Waiting for teacher approval</span>
                                            <?php if ($request['tutor_first_name']): ?>
                                                <div class="text-xs text-blue-600 mt-1">
                                                    <i class="fas fa-info-circle mr-1"></i>Assigned to <?php echo htmlspecialchars($request['tutor_first_name'] . ' ' . $request['tutor_last_name']); ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php elseif ($request['status'] === 'rejected'): ?>
                                            <span class="text-red-400">Request was declined</span>
                                        <?php elseif ($request['status'] === 'completed'): ?>
                                            <span class="text-green-400">Session completed</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Help Information -->
            <div class="mt-8 bg-blue-50 rounded-lg p-6">
                <h3 class="text-lg font-semibold text-navy mb-3">About Tutor Sessions</h3>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm text-gray-600">
                    <div class="space-y-2">
                        <p><strong>👨‍🏫 Teacher Assignment:</strong> Requests go directly to your assigned teacher</p>
                        <p><strong>🕒 Session Duration:</strong> 1-2 hours per session</p>
                        <p><strong>📅 Scheduling:</strong> Sessions are scheduled by your assigned teacher</p>
                    </div>
                    <div class="space-y-2">
                        <p><strong>💻 Platform:</strong> All sessions use Microsoft Teams</p>
                        <p><strong>📞 Contact:</strong> Message your teacher directly for questions</p>
                        <p><strong>⭐ Limits:</strong> Up to 2 sessions per subject per month</p>
                    </div>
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
    </script>
</body>
</html>