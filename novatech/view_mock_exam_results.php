<?php
// view_mock_exam_results.php - View all student submissions with marking deadline
session_start();
require_once 'includes/db.php';
require_once 'includes/config.php';

// Check if teacher is logged in
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit();
}

$teacher_id = $_SESSION['user_id'];
$exam_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$exam_id) {
    header("Location: assignments.php");
    exit();
}

// Helper function to calculate deadline urgency
function getDeadlineUrgency($deadline) {
    if (!$deadline) {
        return [
            'status' => 'no_deadline', 
            'class' => 'bg-gray-100 border-gray-300 text-gray-700', 
            'icon' => 'calendar', 
            'message' => 'No deadline set'
        ];
    }
    
    $now = new DateTime();
    $deadlineDate = new DateTime($deadline);
    $diff = $now->diff($deadlineDate);
    
    $hoursRemaining = ($diff->days * 24) + $diff->h;
    
    if ($deadlineDate < $now) {
        return [
            'status' => 'overdue', 
            'class' => 'bg-red-100 border-red-500 text-red-800', 
            'icon' => 'exclamation-triangle', 
            'message' => 'OVERDUE - Marking should have been completed!'
        ];
    } elseif ($hoursRemaining <= 24) {
        return [
            'status' => 'critical', 
            'class' => 'bg-orange-100 border-orange-500 text-orange-800', 
            'icon' => 'exclamation-circle', 
            'message' => $hoursRemaining . ' hours remaining'
        ];
    } elseif ($hoursRemaining <= 72) {
        return [
            'status' => 'warning', 
            'class' => 'bg-yellow-100 border-yellow-500 text-yellow-800', 
            'icon' => 'clock', 
            'message' => $diff->days . ' days ' . $diff->h . ' hours remaining'
        ];
    } else {
        return [
            'status' => 'ok', 
            'class' => 'bg-green-100 border-green-500 text-green-800', 
            'icon' => 'check-circle', 
            'message' => $diff->days . ' days remaining'
        ];
    }
}

// Get teacher info
$teacher_name = isset($_SESSION['first_name']) && isset($_SESSION['last_name']) 
    ? $_SESSION['first_name'] . ' ' . $_SESSION['last_name'] 
    : ($_SESSION['user_name'] ?? 'Teacher');
$initials = strtoupper(substr($_SESSION['first_name'] ?? 'T', 0, 1) . substr($_SESSION['last_name'] ?? '', 0, 1));

// Initialize database
$database = new Database();
$conn = $database->getConnection();

// Initialize variables with default values
$total_attempts = 0;
$avg_score = 0;
$max_score = 0;
$min_score = 0;
$pending_marking = 0;
$attempts = [];

// Fetch exam details
try {
    $stmt = $conn->prepare("
        SELECT me.*, c.course_name 
        FROM mock_exams me
        LEFT JOIN courses c ON me.course_id = c.id
        WHERE me.id = :exam_id
    ");
    $stmt->execute([':exam_id' => $exam_id]);
    $exam = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$exam) {
        header("Location: assignments.php");
        exit();
    }

    // Verify teacher has access to this exam's course
    $teacher_courses_query = "SELECT DISTINCT course_id FROM student_teacher_assignments WHERE teacher_id = :teacher_id";
    $teacher_courses_stmt = $conn->prepare($teacher_courses_query);
    $teacher_courses_stmt->execute([':teacher_id' => $teacher_id]);
    $teacher_course_ids = $teacher_courses_stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!in_array($exam['course_id'], $teacher_course_ids)) {
        header("Location: assignments.php");
        exit();
    }
    
    // Get all COMPLETED attempts for this exam with student info
    $stmt = $conn->prepare("
        SELECT 
            mea.*,
            s.first_name,
            s.surname as last_name,
            s.email,
            s.id_passport as student_number,
            s.id_passport
        FROM mock_exam_attempts mea
        JOIN students s ON mea.user_id = s.id
        WHERE mea.exam_id = :exam_id
        AND mea.completed_at IS NOT NULL
        ORDER BY mea.completed_at DESC
    ");
    $stmt->execute([':exam_id' => $exam_id]);
    $attempts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Calculate statistics
    $total_attempts = count($attempts);
    $avg_score = 0;
    $max_score = 0;
    $min_score = 0;
    $pending_marking = 0;
    
    if ($total_attempts > 0) {
        $total = 0;
        $min_score = 100; // Initialize min_score only if we have attempts
        
        foreach ($attempts as $attempt) {
            $score = (float)($attempt['score'] ?? 0);
            $total += $score;
            $max_score = max($max_score, $score);
            $min_score = min($min_score, $score);
            
            // Check marking status - handle both null and 'pending'
            $marking_status = $attempt['marking_status'] ?? 'pending';
            if ($marking_status === 'pending' || empty($marking_status)) {
                $pending_marking++;
            }
        }
        
        $avg_score = $total_attempts > 0 ? $total / $total_attempts : 0;
        
        // If no attempts have scores yet, reset min_score
        if ($max_score === 0) {
            $min_score = 0;
        }
    }
    
} catch (PDOException $e) {
    error_log("Error fetching exam results: " . $e->getMessage());
    $attempts = [];
    $total_attempts = 0;
    $avg_score = 0;
    $max_score = 0;
    $min_score = 0;
    $pending_marking = 0;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mock Exam Results - <?php echo htmlspecialchars($exam['title']); ?></title>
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
        
        .badge-excellent { background-color: #d4edda; color: #155724; }
        .badge-good { background-color: #d1ecf1; color: #0c5460; }
        .badge-average { background-color: #fff3cd; color: #856404; }
        .badge-poor { background-color: #f8d7da; color: #721c24; }
        .badge-pending { background-color: #fef3c7; color: #92400e; }
        .badge-graded { background-color: #d1fae5; color: #065f46; }
        
        .result-card { transition: all 0.3s ease; }
        .result-card:hover { transform: translateX(5px); box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
        
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: .5; }
        }
        .animate-pulse { animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite; }
        
        @media print {
            .no-print { display: none !important; }
            body { background-color: white !important; }
        }
    </style>
</head>
<body class="bg-beige">
    <div class="min-h-screen py-8">
        <div class="container mx-auto px-4 max-w-7xl">
            <!-- Success/Error Messages -->
            <?php if (isset($_SESSION['success_message'])): ?>
            <div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-6 rounded">
                <div class="flex items-center">
                    <i class="fas fa-check-circle mr-2"></i>
                    <p><?php echo htmlspecialchars($_SESSION['success_message']); ?></p>
                </div>
            </div>
            <?php unset($_SESSION['success_message']); endif; ?>
            
            <!-- Header -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
                <div class="flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                    <div class="flex items-center">
                        <a href="assignments.php" class="mr-4 text-navy hover:text-gold transition no-print">
                            <i class="fas fa-arrow-left text-2xl"></i>
                        </a>
                        <div>
                            <h1 class="text-2xl font-bold text-navy">
                                <i class="fas fa-chart-bar text-gold mr-2"></i>
                                <?php echo htmlspecialchars($exam['title']); ?>
                            </h1>
                            <p class="text-gray-600 mt-1">
                                <i class="fas fa-book mr-1"></i>
                                <?php echo htmlspecialchars($exam['course_name']); ?>
                            </p>
                        </div>
                    </div>
                    <div class="flex gap-2 no-print">
                        <a href="preview_mock_exam.php?id=<?php echo $exam_id; ?>" class="bg-purple-500 text-white px-4 py-2 rounded-lg hover:bg-purple-600 transition inline-flex items-center">
                            <i class="fas fa-file-alt mr-2"></i>View Exam
                        </a>
                        <button onclick="window.print()" class="bg-gray-500 text-white px-4 py-2 rounded-lg hover:bg-gray-600 transition">
                            <i class="fas fa-print mr-2"></i>Print
                        </button>
                    </div>
                </div>
            </div>
            
            <!-- Marking Deadline Alert -->
            <?php if (!empty($exam['marking_deadline'])): 
                $deadline_urgency = getDeadlineUrgency($exam['marking_deadline']);
            ?>
            <div class="bg-white rounded-xl shadow-lg p-4 mb-6 border-l-4 <?php echo $deadline_urgency['class']; ?>">
                <div class="flex items-center justify-between">
                    <div class="flex items-center flex-1">
                        <div class="w-12 h-12 rounded-full flex items-center justify-center mr-4" style="background-color: rgba(<?php echo $deadline_urgency['status'] === 'overdue' ? '220, 38, 38' : ($deadline_urgency['status'] === 'critical' ? '249, 115, 22' : ($deadline_urgency['status'] === 'warning' ? '234, 179, 8' : '34, 197, 94')); ?>, 0.2);">
                            <i class="fas fa-<?php echo $deadline_urgency['icon']; ?> text-2xl"></i>
                        </div>
                        <div class="flex-1">
                            <h3 class="font-bold text-lg">
                                <i class="fas fa-calendar-check mr-1"></i>
                                Marking Deadline: <?php echo date('l, M j, Y \a\t g:i A', strtotime($exam['marking_deadline'])); ?>
                            </h3>
                            <p class="text-sm mt-1">
                                <strong><?php echo $deadline_urgency['message']; ?></strong>
                                <?php if ($pending_marking > 0): ?>
                                    | <?php echo $pending_marking; ?> submission<?php echo $pending_marking !== 1 ? 's' : ''; ?> still pending
                                <?php else: ?>
                                    | All submissions have been marked ✓
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                    <?php if ($deadline_urgency['status'] === 'overdue' && $pending_marking > 0): ?>
                    <div class="ml-4">
                        <span class="px-4 py-2 bg-red-600 text-white rounded-lg font-bold animate-pulse inline-flex items-center">
                            <i class="fas fa-exclamation-triangle mr-2"></i>ACTION REQUIRED
                        </span>
                    </div>
                    <?php elseif ($deadline_urgency['status'] === 'critical' && $pending_marking > 0): ?>
                    <div class="ml-4">
                        <span class="px-4 py-2 bg-orange-600 text-white rounded-lg font-bold inline-flex items-center">
                            <i class="fas fa-hourglass-end mr-2"></i>URGENT
                        </span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
            
            <!-- Statistics Cards -->
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-4 mb-6">
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-blue-500">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-600 text-xs font-medium mb-1">Total Attempts</p>
                            <h3 class="text-2xl font-bold text-navy"><?php echo (int)$total_attempts; ?></h3>
                        </div>
                        <div class="w-10 h-10 bg-blue-100 rounded-lg flex items-center justify-center">
                            <i class="fas fa-users text-blue-600"></i>
                        </div>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-green-500">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-600 text-xs font-medium mb-1">Average Score</p>
                            <h3 class="text-2xl font-bold text-navy"><?php echo $total_attempts > 0 ? number_format($avg_score, 1) : '0.0'; ?>%</h3>
                        </div>
                        <div class="w-10 h-10 bg-green-100 rounded-lg flex items-center justify-center">
                            <i class="fas fa-chart-line text-green-600"></i>
                        </div>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-purple-500">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-600 text-xs font-medium mb-1">Highest Score</p>
                            <h3 class="text-2xl font-bold text-navy"><?php echo $total_attempts > 0 ? number_format($max_score, 1) . '%' : 'N/A'; ?></h3>
                        </div>
                        <div class="w-10 h-10 bg-purple-100 rounded-lg flex items-center justify-center">
                            <i class="fas fa-trophy text-purple-600"></i>
                        </div>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-red-500">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-600 text-xs font-medium mb-1">Lowest Score</p>
                            <h3 class="text-2xl font-bold text-navy"><?php echo $total_attempts > 0 ? number_format($min_score, 1) . '%' : 'N/A'; ?></h3>
                        </div>
                        <div class="w-10 h-10 bg-red-100 rounded-lg flex items-center justify-center">
                            <i class="fas fa-arrow-down text-red-600"></i>
                        </div>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-orange-500">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-gray-600 text-xs font-medium mb-1">Pending Marking</p>
                            <h3 class="text-2xl font-bold text-navy"><?php echo (int)$pending_marking; ?></h3>
                        </div>
                        <div class="w-10 h-10 bg-orange-100 rounded-lg flex items-center justify-center">
                            <i class="fas fa-clock text-orange-600"></i>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- Submissions List -->
            <div class="bg-white rounded-xl shadow-lg p-6">
                <div class="flex items-center justify-between mb-6">
                    <h2 class="text-xl font-bold text-navy">
                        <i class="fas fa-list mr-2"></i>Student Submissions
                    </h2>
                    <div class="flex gap-2 items-center no-print">
                        <span class="text-sm text-gray-600">Filter:</span>
                        <select id="statusFilter" class="border border-gray-300 rounded-lg px-3 py-1 text-sm">
                            <option value="all">All Status</option>
                            <option value="pending" <?php echo (isset($_GET['filter']) && $_GET['filter'] === 'pending') ? 'selected' : ''; ?>>Pending Marking</option>
                            <option value="completed">Marked</option>
                        </select>
                    </div>
                </div>
                
                <?php if ($total_attempts === 0): ?>
                    <div class="text-center py-12">
                        <i class="fas fa-inbox text-gray-400 text-6xl mb-4"></i>
                        <h3 class="text-gray-600 text-lg font-semibold">No Completed Submissions Yet</h3>
                        <p class="text-gray-500 mt-2">Students haven't completed this exam yet</p>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase">Student</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase">Student Number</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase">Score</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase">Status</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase">Submitted At</th>
                                    <th class="px-4 py-3 text-center text-xs font-semibold text-gray-700 uppercase no-print">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200">
                                <?php foreach ($attempts as $attempt): 
                                    $score = (float)($attempt['score'] ?? 0);
                                    $performanceClass = $score >= 75 ? 'excellent' : ($score >= 60 ? 'good' : ($score >= 50 ? 'average' : 'poor'));
                                    $studentName = htmlspecialchars($attempt['first_name'] . ' ' . $attempt['last_name']);
                                    
                                    // Get marking status - handle both null and 'pending'
                                    $status = $attempt['marking_status'] ?? 'pending';
                                    if (empty($status)) {
                                        $status = 'pending';
                                    }
                                    
                                    // Get student number - already aliased in query
                                    $student_number = $attempt['student_number'] ?? 'N/A';
                                    
                                    $submittedAt = $attempt['completed_at'] ?? $attempt['submitted_at'] ?? $attempt['start_time'];
                                ?>
                                <tr class="result-card hover:bg-gray-50" data-status="<?php echo $status; ?>">
                                    <td class="px-4 py-4">
                                        <div class="flex items-center">
                                            <div class="w-10 h-10 bg-navy rounded-full flex items-center justify-center mr-3">
                                                <span class="text-white font-bold text-sm">
                                                    <?php echo strtoupper(substr($attempt['first_name'], 0, 1) . substr($attempt['last_name'], 0, 1)); ?>
                                                </span>
                                            </div>
                                            <div>
                                                <p class="font-semibold text-navy"><?php echo $studentName; ?></p>
                                                <p class="text-xs text-gray-500"><?php echo htmlspecialchars($attempt['email'] ?? ''); ?></p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-4 text-sm text-gray-700">
                                        <?php echo htmlspecialchars($student_number); ?>
                                    </td>
                                    <td class="px-4 py-4">
                                        <?php if ($status === 'pending'): ?>
                                            <span class="px-3 py-1 text-sm font-semibold rounded-full bg-yellow-100 text-yellow-800">
                                                <i class="fas fa-clock mr-1"></i>Awaiting Marking
                                            </span>
                                        <?php else: ?>
                                            <span class="px-3 py-1 text-sm font-semibold rounded-full badge-<?php echo $performanceClass; ?>">
                                                <?php echo number_format($score, 1); ?>%
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-4 py-4">
                                        <span class="px-3 py-1 text-xs font-semibold rounded-full <?php echo $status === 'pending' ? 'bg-orange-100 text-orange-800' : 'bg-green-100 text-green-800'; ?>">
                                            <i class="fas fa-<?php echo $status === 'pending' ? 'clock' : 'check-circle'; ?> mr-1"></i>
                                            <?php echo $status === 'pending' ? 'Pending' : 'Marked'; ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-4 text-sm text-gray-600">
                                        <?php echo $submittedAt ? date('M d, Y H:i', strtotime($submittedAt)) : 'N/A'; ?>
                                    </td>
                                    <td class="px-4 py-4 text-center no-print">
                                        <div class="flex gap-2 justify-center">
                                            <a href="mark_mock_exam.php?attempt_id=<?php echo $attempt['id']; ?>" 
                                               class="bg-blue-500 text-white px-3 py-1 rounded hover:bg-blue-600 transition text-sm inline-flex items-center">
                                                <i class="fas fa-pen mr-1"></i>
                                                <?php echo $status === 'pending' ? 'Mark Now' : 'Review'; ?>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <script>
        // Filter submissions by status
        document.getElementById('statusFilter')?.addEventListener('change', function() {
            const filterValue = this.value;
            const rows = document.querySelectorAll('tr[data-status]');
            
            rows.forEach(row => {
                if (filterValue === 'all') {
                    row.style.display = '';
                } else if (filterValue === 'pending' && row.dataset.status === 'pending') {
                    row.style.display = '';
                } else if (filterValue === 'completed' && row.dataset.status !== 'pending') {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
        });
        
        // Auto-filter if URL parameter is set
        document.addEventListener('DOMContentLoaded', function() {
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('filter')) {
                document.getElementById('statusFilter').dispatchEvent(new Event('change'));
            }
        });
    </script>
</body>
</html>