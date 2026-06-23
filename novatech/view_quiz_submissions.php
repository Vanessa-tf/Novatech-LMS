<?php
// view_quiz_submissions.php - View student quiz submissions with lockdown tracking (FIXED)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'includes/config.php';
require_once 'includes/db.php';
require_once 'models/Course.php';

// Check if user is teacher
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'teacher') {
    header('Location: login.php');
    exit;
}

// Initialize
$database = new Database();
$pdo = $database->getConnection();
$course = new Course();

$teacher_id = $_SESSION['user_id'];
$display_name = $_SESSION['first_name'] ?? 'Teacher';
$initials = isset($_SESSION['first_name'], $_SESSION['last_name']) 
    ? strtoupper(substr($_SESSION['first_name'], 0, 1) . substr($_SESSION['last_name'], 0, 1))
    : 'T';

// Get filter parameters
$filter_course = $_GET['course_id'] ?? '';
$filter_quiz = $_GET['quiz_id'] ?? '';
$filter_violations = $_GET['violations'] ?? '';
$filter_grading = $_GET['grading_status'] ?? '';

// Build query with filters
$query = "
    SELECT 
        lqa.*,
        s.first_name,
        s.surname,
        s.email,
        cc.title as quiz_title,
        cc.quiz_content,
        cc.passing_percentage,
        c.course_name,
        c.id as course_id,
        (SELECT COUNT(*) FROM quiz_violations WHERE attempt_id = lqa.id) as violation_detail_count
    FROM lockdown_quiz_attempts lqa
    JOIN students s ON lqa.user_id = s.id
    JOIN course_content cc ON lqa.content_id = cc.id
    JOIN courses c ON lqa.course_id = c.id
    WHERE 1=1
";

$params = [];

if (!empty($filter_course)) {
    $query .= " AND lqa.course_id = ?";
    $params[] = $filter_course;
}

if (!empty($filter_quiz)) {
    $query .= " AND lqa.content_id = ?";
    $params[] = $filter_quiz;
}

if ($filter_violations === 'high') {
    $query .= " AND lqa.violations >= 2";
} elseif ($filter_violations === 'any') {
    $query .= " AND lqa.violations > 0";
}

if (!empty($filter_grading)) {
    $query .= " AND lqa.grading_status = ?";
    $params[] = $filter_grading;
}

$query .= " ORDER BY lqa.submitted_at DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$quiz_attempts = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get all courses for filter
$stmt = $pdo->query("SELECT * FROM courses ORDER BY course_name");
$all_courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get all quizzes for filter
$stmt = $pdo->query("SELECT cc.id, cc.title, c.course_name 
                     FROM course_content cc 
                     JOIN courses c ON cc.course_id = c.id 
                     WHERE cc.content_type = 'quiz' 
                     ORDER BY c.course_name, cc.title");
$all_quizzes = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate statistics
$stmt = $pdo->query("SELECT COUNT(*) as count FROM lockdown_quiz_attempts");
$total_count = $stmt->fetch()['count'];

$stmt = $pdo->query("SELECT COUNT(*) as count FROM lockdown_quiz_attempts WHERE violations >= 2");
$high_violation_count = $stmt->fetch()['count'];

$stmt = $pdo->query("SELECT COUNT(*) as count FROM lockdown_quiz_attempts WHERE grading_status = 'pending'");
$pending_grading_count = $stmt->fetch()['count'];

$stmt = $pdo->query("SELECT AVG(COALESCE(final_percentage, percentage)) as avg FROM lockdown_quiz_attempts");
$avg_score = round($stmt->fetch()['avg'] ?? 0, 1);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quiz Submissions - Teacher Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .bg-navy { background-color: #1e3a6c; }
        .bg-purple { background-color: #7c3aed; }
        .bg-beige { background-color: #f5f5dc; }
        .text-navy { color: #1e3a6c; }
    </style>
</head>
<body class="bg-beige">
    <!-- Header -->
    <header class="bg-white shadow-md">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center space-x-4">
                    <a href="assignments.php" class="text-gray-600 hover:text-navy">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Assignments
                    </a>
                    <div class="border-l border-gray-300 h-6"></div>
                    <h1 class="text-xl font-bold text-navy">Quiz Submissions & Security</h1>
                </div>
                <div class="flex items-center space-x-4">
                    <div class="w-8 h-8 bg-purple rounded-full flex items-center justify-center">
                        <span class="text-white font-bold text-sm"><?php echo htmlspecialchars($initials); ?></span>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <main class="container mx-auto px-6 py-8">
        <!-- Statistics Cards -->
        <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-clipboard-check text-blue-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $total_count; ?></h3>
                <p class="text-gray-600">Total Submissions</p>
            </div>
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-orange-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-exclamation-triangle text-orange-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $high_violation_count; ?></h3>
                <p class="text-gray-600">High Violations (2+)</p>
            </div>
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-yellow-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-clock text-yellow-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $pending_grading_count; ?></h3>
                <p class="text-gray-600">Pending Grading</p>
            </div>
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-chart-line text-green-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $avg_score; ?>%</h3>
                <p class="text-gray-600">Average Score</p>
            </div>
        </div>

        <!-- Filters -->
        <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
            <form method="GET" class="grid grid-cols-1 md:grid-cols-5 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Course</label>
                    <select name="course_id" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                        <option value="">All Courses</option>
                        <?php foreach ($all_courses as $c): ?>
                        <option value="<?php echo $c['id']; ?>" <?php echo $filter_course == $c['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($c['course_name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Quiz</label>
                    <select name="quiz_id" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                        <option value="">All Quizzes</option>
                        <?php foreach ($all_quizzes as $q): ?>
                        <option value="<?php echo $q['id']; ?>" <?php echo $filter_quiz == $q['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($q['course_name'] . ' - ' . $q['title']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Violations</label>
                    <select name="violations" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                        <option value="">All Attempts</option>
                        <option value="any" <?php echo $filter_violations === 'any' ? 'selected' : ''; ?>>Any Violations</option>
                        <option value="high" <?php echo $filter_violations === 'high' ? 'selected' : ''; ?>>High Risk (2+)</option>
                    </select>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Grading Status</label>
                    <select name="grading_status" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                        <option value="">All Status</option>
                        <option value="pending" <?php echo $filter_grading === 'pending' ? 'selected' : ''; ?>>Pending Grading</option>
                        <option value="graded" <?php echo $filter_grading === 'graded' ? 'selected' : ''; ?>>Teacher Graded</option>
                        <option value="auto_graded" <?php echo $filter_grading === 'auto_graded' ? 'selected' : ''; ?>>Auto Graded</option>
                    </select>
                </div>
                
                <div class="flex items-end gap-2">
                    <button type="submit" class="flex-1 bg-purple text-white px-6 py-2 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-filter mr-2"></i>Apply
                    </button>
                    <a href="view_quiz_submissions.php" class="bg-gray-200 text-gray-700 px-4 py-2 rounded-lg hover:bg-gray-300 transition">
                        <i class="fas fa-redo"></i>
                    </a>
                </div>
            </form>
        </div>

        <!-- Quiz Submissions -->
        <?php if (empty($quiz_attempts)): ?>
        <div class="bg-white rounded-xl shadow-lg p-12 text-center">
            <i class="fas fa-clipboard-check text-gray-400 text-6xl mb-4"></i>
            <h2 class="text-2xl font-bold text-navy mb-2">No Quiz Submissions Found</h2>
            <p class="text-gray-600">Try adjusting your filters or check back later.</p>
        </div>
        <?php else: ?>
        
        <div class="space-y-6">
            <?php foreach ($quiz_attempts as $attempt): ?>
            <?php
                $questions = !empty($attempt['quiz_content']) ? json_decode($attempt['quiz_content'], true) : [];
                $student_answers = !empty($attempt['student_answers']) ? json_decode($attempt['student_answers'], true) : [];
                
                // Use final scores if available, otherwise use auto scores
                $display_score = $attempt['final_score'] ?? $attempt['score'];
                $display_percentage = $attempt['final_percentage'] ?? $attempt['percentage'];
                $total_marks = $attempt['total_marks'] ?? $attempt['total_questions'];
                
                $passing_percentage = $attempt['passing_percentage'] ?? 50.00;
                $pass_status = $display_percentage >= $passing_percentage ? 'pass' : 'fail';
                $violation_level = $attempt['violations'] >= 3 ? 'critical' : ($attempt['violations'] >= 2 ? 'high' : ($attempt['violations'] > 0 ? 'medium' : 'none'));
            ?>
            
            <div class="bg-white rounded-xl shadow-lg overflow-hidden">
                <!-- Header -->
                <div class="bg-gradient-to-r from-purple-600 to-indigo-600 p-6 text-white">
                    <div class="flex justify-between items-start">
                        <div>
                            <h3 class="text-xl font-bold mb-2"><?php echo htmlspecialchars($attempt['quiz_title']); ?></h3>
                            <p class="text-purple-100"><i class="fas fa-book mr-2"></i><?php echo htmlspecialchars($attempt['course_name']); ?></p>
                        </div>
                        <div class="text-right">
                            <div class="text-3xl font-bold mb-1"><?php echo number_format($display_percentage, 1); ?>%</div>
                            <span class="px-3 py-1 bg-white bg-opacity-20 rounded-full text-sm">
                                <?php echo $display_score; ?> / <?php echo $total_marks; ?>
                            </span>
                            <?php if ($attempt['grading_status']): ?>
                            <div class="mt-2">
                                <span class="px-2 py-1 bg-white bg-opacity-30 rounded text-xs">
                                    <?php 
                                    echo $attempt['grading_status'] === 'pending' ? 'Needs Grading' : 
                                        ($attempt['grading_status'] === 'graded' ? 'Teacher Graded' : 'Auto Graded'); 
                                    ?>
                                </span>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="p-6">
                    <!-- Student Info -->
                    <div class="flex items-center justify-between mb-6 pb-4 border-b">
                        <div class="flex items-center space-x-4">
                            <div class="w-12 h-12 bg-purple-100 rounded-full flex items-center justify-center">
                                <span class="text-purple-700 font-bold">
                                    <?php echo strtoupper(substr($attempt['first_name'], 0, 1) . substr($attempt['surname'], 0, 1)); ?>
                                </span>
                            </div>
                            <div>
                                <p class="font-semibold text-navy"><?php echo htmlspecialchars($attempt['first_name'] . ' ' . $attempt['surname']); ?></p>
                                <p class="text-sm text-gray-600"><?php echo htmlspecialchars($attempt['email']); ?></p>
                            </div>
                        </div>
                        <div class="text-right text-sm text-gray-600">
                            <i class="fas fa-calendar-alt mr-1"></i>
                            <?php echo date('M j, Y g:i A', strtotime($attempt['submitted_at'])); ?>
                        </div>
                    </div>

                    <!-- Action Buttons -->
                    <div class="mb-6 flex gap-3">
                        <?php if ($attempt['grading_status'] === 'pending' || $attempt['grading_status'] === 'graded'): ?>
                        <a href="mark_quiz_submission.php?attempt_id=<?php echo $attempt['id']; ?>" 
                           class="bg-indigo-600 text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition font-medium">
                            <i class="fas fa-edit mr-2"></i>
                            <?php echo $attempt['grading_status'] === 'graded' ? 'Review Marking' : 'Mark Quiz'; ?>
                        </a>
                        <?php endif; ?>
                        <a href="view_quiz_feedback.php?attempt_id=<?php echo $attempt['id']; ?>" 
                          
                        </a>
                    </div>

                    <!-- Violation Alert -->
                    <?php if ($attempt['violations'] > 0): ?>
                    <div class="mb-6 p-4 <?php echo $violation_level === 'critical' ? 'bg-red-50 border-l-4 border-red-500' : 'bg-orange-50 border-l-4 border-orange-500'; ?> rounded">
                        <div class="flex items-start">
                            <i class="fas fa-exclamation-triangle <?php echo $violation_level === 'critical' ? 'text-red-600' : 'text-orange-600'; ?> text-xl mr-3 mt-1"></i>
                            <div class="flex-1">
                                <h4 class="font-bold <?php echo $violation_level === 'critical' ? 'text-red-800' : 'text-orange-800'; ?> mb-2">
                                    Security Violations Detected: <?php echo $attempt['violations']; ?>
                                </h4>
                                <button onclick="toggleViolations(<?php echo $attempt['id']; ?>)" class="text-sm underline <?php echo $violation_level === 'critical' ? 'text-red-700' : 'text-orange-700'; ?> hover:no-underline">
                                    View detailed violation log
                                </button>
                                <div id="violations-<?php echo $attempt['id']; ?>" class="hidden mt-4 space-y-2">
                                    <p class="text-sm">Loading violation details...</p>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Answers Review -->
                    <details class="group">
                        <summary class="cursor-pointer list-none flex items-center justify-between p-4 bg-gray-50 rounded-lg hover:bg-gray-100 transition">
                            <span class="font-semibold text-navy">
                                <i class="fas fa-list-check mr-2"></i>Review Answers (<?php echo count($questions); ?> questions)
                            </span>
                            <i class="fas fa-chevron-down group-open:rotate-180 transition-transform"></i>
                        </summary>
                        <div class="mt-4 space-y-4">
                            <?php if (is_array($questions) && is_array($student_answers) && !empty($questions)): ?>
                            <?php foreach ($questions as $index => $question): ?>
                            <?php 
                                $student_answer = $student_answers[$index] ?? '';
                                $correct_answer = $question['correct_answer'] ?? '';
                                $question_type = $question['type'] ?? 'multiple_choice';
                                
                                // Determine if answer is correct
                                if ($question_type === 'short_answer' || $correct_answer === 'TEACHER_GRADED') {
                                    $is_correct = null; // Will be determined by teacher
                                    $card_class = 'border-yellow-200 bg-yellow-50';
                                    $status_text = 'Pending Review';
                                    $status_class = 'bg-yellow-100 text-yellow-800';
                                    $icon = 'clock';
                                } else {
                                    $is_correct = strtolower(trim($student_answer)) === strtolower(trim($correct_answer));
                                    $card_class = $is_correct ? 'border-green-200 bg-green-50' : 'border-red-200 bg-red-50';
                                    $status_text = $is_correct ? 'Correct' : 'Incorrect';
                                    $status_class = $is_correct ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800';
                                    $icon = $is_correct ? 'check' : 'times';
                                }
                            ?>
                            <div class="border-2 <?php echo $card_class; ?> rounded-lg p-4">
                                <div class="flex items-start justify-between mb-2">
                                    <div>
                                        <h5 class="font-semibold text-navy">Question <?php echo $index + 1; ?></h5>
                                        <span class="text-xs text-gray-600">
                                            Type: <?php echo ucfirst(str_replace('_', ' ', $question_type)); ?>
                                            | Marks: <?php echo $question['marks'] ?? 1; ?>
                                        </span>
                                    </div>
                                    <span class="px-2 py-1 rounded text-xs font-medium <?php echo $status_class; ?>">
                                        <i class="fas fa-<?php echo $icon; ?> mr-1"></i>
                                        <?php echo $status_text; ?>
                                    </span>
                                </div>
                                <p class="text-gray-700 mb-3"><?php echo nl2br(htmlspecialchars($question['question'])); ?></p>
                                
                                <?php if (!empty($question['options']) && is_array($question['options'])): ?>
                                <div class="mb-3 bg-gray-100 p-3 rounded">
                                    <p class="text-xs font-medium text-gray-600 mb-2">Options:</p>
                                    <ul class="text-sm space-y-1">
                                        <?php foreach ($question['options'] as $opt_index => $option): ?>
                                        <li class="<?php echo $student_answer === $option ? 'font-bold text-blue-700' : ''; ?>">
                                            <?php echo chr(65 + $opt_index); ?>. <?php echo htmlspecialchars($option); ?>
                                            <?php if ($student_answer === $option): ?>
                                                <span class="text-xs text-blue-600">(Selected)</span>
                                            <?php endif; ?>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                                <?php endif; ?>
                                
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                    <div>
                                        <span class="text-xs font-medium text-gray-600">Student Answer:</span>
                                        <p class="text-sm font-medium text-gray-800">
                                            <?php echo $student_answer ? nl2br(htmlspecialchars($student_answer)) : '<em class="text-gray-500">No answer provided</em>'; ?>
                                        </p>
                                    </div>
                                    <?php if ($question_type !== 'short_answer' && $correct_answer !== 'TEACHER_GRADED' && !$is_correct): ?>
                                    <div>
                                        <span class="text-xs font-medium text-gray-600">Correct Answer:</span>
                                        <p class="text-sm font-medium text-green-700">
                                            <?php echo htmlspecialchars($correct_answer); ?>
                                        </p>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                            <?php else: ?>
                            <div class="text-center py-8 text-gray-500">
                                <i class="fas fa-exclamation-circle text-2xl mb-2"></i>
                                <p>No question data available or answers not found.</p>
                            </div>
                            <?php endif; ?>
                        </div>
                    </details>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </main>

    <script>
        function toggleViolations(attemptId) {
            const container = document.getElementById('violations-' + attemptId);
            
            if (container.classList.contains('hidden')) {
                // Load violations via AJAX
                fetch('get_violations.php?attempt_id=' + attemptId)
                    .then(response => response.json())
                    .then(data => {
                        if (data.length === 0) {
                            container.innerHTML = '<p class="text-sm text-gray-600">No detailed logs available.</p>';
                        } else {
                            let html = '<div class="space-y-2">';
                            data.forEach(v => {
                                const time = new Date(v.logged_at).toLocaleString();
                                html += `
                                    <div class="bg-white border border-gray-200 rounded p-3">
                                        <div class="flex items-center justify-between mb-1">
                                            <span class="text-xs font-medium text-orange-600">${v.violation_type}</span>
                                            <span class="text-xs text-gray-500">${time}</span>
                                        </div>
                                        <p class="text-sm text-gray-700">${v.violation_message}</p>
                                    </div>
                                `;
                            });
                            html += '</div>';
                            container.innerHTML = html;
                        }
                        container.classList.remove('hidden');
                    })
                    .catch(error => {
                        container.innerHTML = '<p class="text-sm text-red-600">Error loading violations.</p>';
                        container.classList.remove('hidden');
                    });
            } else {
                container.classList.add('hidden');
            }
        }
    </script>
</body>
</html>