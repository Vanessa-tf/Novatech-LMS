<?php
// student_quiz_results.php - Student's quiz history and results page
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'includes/config.php';
require_once 'includes/db.php';

requireRole('student');

$database = new Database();
$pdo = $database->getConnection();

$user_id = $_SESSION['user_id'];
$first_name = $_SESSION['first_name'] ?? 'Student';
$last_name = $_SESSION['last_name'] ?? '';
$display_name = trim($first_name . ' ' . $last_name);
$initials = strtoupper(
    (strlen($first_name) > 0 ? substr($first_name, 0, 1) : 'S') . 
    (strlen($last_name) > 0 ? substr($last_name, 0, 1) : '')
);

// Get filter parameters
$filter_course = $_GET['course_id'] ?? '';

// Build query
$query = "
    SELECT 
        lqa.*,
        cc.title as quiz_title,
        cc.quiz_content,
        c.course_name,
        c.id as course_id
    FROM lockdown_quiz_attempts lqa
    JOIN course_content cc ON lqa.content_id = cc.id
    JOIN courses c ON lqa.course_id = c.id
    WHERE lqa.user_id = ?
";

$params = [$user_id];

if (!empty($filter_course)) {
    $query .= " AND lqa.course_id = ?";
    $params[] = $filter_course;
}

$query .= " ORDER BY lqa.submitted_at DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$quiz_attempts = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get all enrolled courses for filter
$stmt = $pdo->prepare("
    SELECT DISTINCT c.id, c.course_name
    FROM courses c
    JOIN enrollments e ON c.id = e.course_id
    WHERE e.user_id = ?
    ORDER BY c.course_name
");
$stmt->execute([$user_id]);
$enrolled_courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate statistics
$total_quizzes = count($quiz_attempts);
$total_passed = count(array_filter($quiz_attempts, fn($a) => $a['percentage'] >= 50));
$avg_score = $total_quizzes > 0 ? round(array_sum(array_column($quiz_attempts, 'percentage')) / $total_quizzes, 1) : 0;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Quiz Results - NovaTech FET College</title>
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
    <header class="bg-white shadow-md">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center space-x-4">
                    <a href="course-content.php" class="text-gray-600 hover:text-navy">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Dashboard
                    </a>
                    <div class="border-l border-gray-300 h-6"></div>
                    <h1 class="text-xl font-bold text-navy">My Quiz Results</h1>
                </div>
                <div class="w-8 h-8 bg-purple rounded-full flex items-center justify-center">
                    <span class="text-white font-bold text-sm"><?php echo htmlspecialchars($initials); ?></span>
                </div>
            </div>
        </div>
    </header>

    <main class="container mx-auto px-6 py-8">
        <!-- Statistics Cards -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-clipboard-check text-blue-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $total_quizzes; ?></h3>
                <p class="text-gray-600">Quizzes Taken</p>
            </div>
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-check-circle text-green-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $total_passed; ?></h3>
                <p class="text-gray-600">Passed (50%+)</p>
            </div>
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-purple-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-chart-line text-purple-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $avg_score; ?>%</h3>
                <p class="text-gray-600">Average Score</p>
            </div>
        </div>

        <!-- Filters -->
        <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
            <form method="GET" class="flex flex-wrap gap-4 items-end">
                <div class="flex-1 min-w-[200px]">
                    <label class="block text-sm font-medium text-gray-700 mb-2">Filter by Course</label>
                    <select name="course_id" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                        <option value="">All Courses</option>
                        <?php foreach ($enrolled_courses as $course): ?>
                        <option value="<?php echo $course['id']; ?>" <?php echo $filter_course == $course['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($course['course_name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="bg-purple text-white px-6 py-2 rounded-lg hover:bg-indigo-700 transition">
                    <i class="fas fa-filter mr-2"></i>Apply
                </button>
                <?php if (!empty($filter_course)): ?>
                <a href="student_quiz_results.php" class="bg-gray-200 text-gray-700 px-4 py-2 rounded-lg hover:bg-gray-300 transition">
                    <i class="fas fa-times mr-2"></i>Clear
                </a>
                <?php endif; ?>
            </form>
        </div>

        <!-- Quiz Results -->
        <?php if (empty($quiz_attempts)): ?>
        <div class="bg-white rounded-xl shadow-lg p-12 text-center">
            <i class="fas fa-clipboard-list text-gray-400 text-6xl mb-4"></i>
            <h2 class="text-2xl font-bold text-navy mb-2">No Quiz Results Yet</h2>
            <p class="text-gray-600 mb-6">You haven't completed any quizzes yet. Visit your courses to start learning!</p>
            <a href="course-content.php" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition inline-flex items-center">
                <i class="fas fa-arrow-left mr-2"></i>Go to Dashboard
            </a>
        </div>
        <?php else: ?>
        
        <div class="space-y-6">
            <?php foreach ($quiz_attempts as $attempt): ?>
            <?php
                $pass_status = $attempt['percentage'] >= 50;
                $has_violations = $attempt['violations'] > 0;
                $grade_color = $pass_status ? 'green' : 'red';
            ?>
            
            <div class="bg-white rounded-xl shadow-lg overflow-hidden hover:shadow-xl transition">
                <div class="bg-gradient-to-r from-<?php echo $grade_color; ?>-500 to-<?php echo $grade_color; ?>-600 p-6 text-white">
                    <div class="flex justify-between items-start">
                        <div class="flex-1">
                            <h3 class="text-xl font-bold mb-1"><?php echo htmlspecialchars($attempt['quiz_title']); ?></h3>
                            <p class="text-<?php echo $grade_color; ?>-100 text-sm">
                                <i class="fas fa-book mr-2"></i><?php echo htmlspecialchars($attempt['course_name']); ?>
                            </p>
                        </div>
                        <div class="text-right">
                            <div class="text-4xl font-bold mb-1"><?php echo $attempt['percentage']; ?>%</div>
                            <div class="text-sm text-<?php echo $grade_color; ?>-100">
                                <?php echo $attempt['score']; ?> / <?php echo $attempt['total_questions']; ?> correct
                            </div>
                        </div>
                    </div>
                </div>

                <div class="p-6">
                    <div class="flex flex-wrap items-center justify-between gap-4 mb-4">
                        <div class="flex items-center space-x-4">
                            <span class="px-3 py-1 bg-<?php echo $grade_color; ?>-100 text-<?php echo $grade_color; ?>-800 rounded-full text-sm font-medium">
                                <i class="fas fa-<?php echo $pass_status ? 'check-circle' : 'times-circle'; ?> mr-1"></i>
                                <?php echo $pass_status ? 'Passed' : 'Failed'; ?>
                            </span>
                            <?php if ($has_violations): ?>
                            <span class="px-3 py-1 bg-orange-100 text-orange-800 rounded-full text-sm">
                                <i class="fas fa-exclamation-triangle mr-1"></i>
                                <?php echo $attempt['violations']; ?> Violation(s)
                            </span>
                            <?php endif; ?>
                        </div>
                        <div class="text-sm text-gray-600">
                            <i class="fas fa-calendar-alt mr-1"></i>
                            <?php echo date('M j, Y g:i A', strtotime($attempt['submitted_at'])); ?>
                        </div>
                    </div>

                    <div class="flex gap-3">
                        <a href="view_quiz_feedback.php?attempt_id=<?php echo $attempt['id']; ?>" class="flex-1 bg-purple text-white py-3 px-4 rounded-lg hover:bg-indigo-700 transition text-center font-medium">
                            <i class="fas fa-eye mr-2"></i>View Detailed Results
                        </a>
                        
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </main>
</body>
</html>