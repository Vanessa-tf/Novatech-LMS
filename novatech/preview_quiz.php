<?php
// preview_quiz.php - Teacher preview of quiz before students take it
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

$course = new Course();

// Get content ID from URL
$content_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$content_id) {
    header('Location: assignments.php');
    exit;
}

// Get the quiz content
$content = $course->getContentByIdAndType($content_id, 'quiz');

if (!$content) {
    header('Location: assignments.php');
    exit;
}

// Parse quiz content
$questions = [];
$total_marks = 0;
if (!empty($content['quiz_content'])) {
    $quiz_data = json_decode($content['quiz_content'], true);
    if ($quiz_data && is_array($quiz_data)) {
        $questions = $quiz_data;
        foreach ($questions as $q) {
            $total_marks += ($q['marks'] ?? 1);
        }
    }
}

$teacher_id = $_SESSION['user_id'];
$display_name = $_SESSION['first_name'] ?? 'Teacher';
$initials = isset($_SESSION['first_name'], $_SESSION['last_name']) 
    ? strtoupper(substr($_SESSION['first_name'], 0, 1) . substr($_SESSION['last_name'], 0, 1))
    : 'T';

// Get quiz statistics
$database = new Database();
$pdo = $database->getConnection();

$stmt = $pdo->prepare("
    SELECT 
        COUNT(*) as attempt_count,
        AVG(percentage) as avg_score,
        MAX(percentage) as highest_score,
        MIN(percentage) as lowest_score
    FROM lockdown_quiz_attempts
    WHERE content_id = ?
");
$stmt->execute([$content_id]);
$stats = $stmt->fetch(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Preview Quiz - <?php echo htmlspecialchars($content['title']); ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .bg-navy { background-color: #1e3a6c; }
        .bg-purple { background-color: #7c3aed; }
        .bg-beige { background-color: #f5f5dc; }
        .text-navy { color: #1e3a6c; }
        .badge-mcq { background-color: #3b82f6; color: white; padding: 0.25rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; }
        .badge-short { background-color: #10b981; color: white; padding: 0.25rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; }
    </style>
</head>
<body class="bg-beige">
    <header class="bg-white shadow-md">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center space-x-4">
                    <a href="assignments.php" class="text-gray-600 hover:text-navy">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Assignments
                    </a>
                    <div class="border-l border-gray-300 h-6"></div>
                    <div>
                        <h1 class="text-xl font-bold text-navy">Preview Quiz</h1>
                        <p class="text-sm text-gray-600"><?php echo htmlspecialchars($content['course_name']); ?></p>
                    </div>
                </div>
                <div class="flex items-center space-x-4">
                    <a href="view_quiz_submissions.php?quiz_id=<?php echo $content_id; ?>" class="bg-blue-500 text-white px-4 py-2 rounded-lg hover:bg-blue-600 transition text-sm">
                        <i class="fas fa-eye mr-2"></i>View Submissions
                    </a>
                    <div class="w-8 h-8 bg-purple rounded-full flex items-center justify-center">
                        <span class="text-white font-bold text-sm"><?php echo htmlspecialchars($initials); ?></span>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <main class="container mx-auto px-6 py-8 max-w-5xl">
        <!-- Quiz Header -->
        <div class="bg-gradient-to-r from-purple-600 to-indigo-600 rounded-xl shadow-lg p-8 text-white mb-8">
            <h2 class="text-3xl font-bold mb-2"><?php echo htmlspecialchars($content['title']); ?></h2>
            <?php if (!empty($content['description'])): ?>
            <p class="text-purple-100 mb-4"><?php echo nl2br(htmlspecialchars($content['description'])); ?></p>
            <?php endif; ?>
            <div class="flex flex-wrap gap-4 mt-4">
                <div class="bg-white bg-opacity-20 rounded-lg px-4 py-2">
                    <i class="fas fa-question-circle mr-2"></i>
                    <?php echo count($questions); ?> Questions
                </div>
                <div class="bg-white bg-opacity-20 rounded-lg px-4 py-2">
                    <i class="fas fa-star mr-2"></i>
                    <?php echo $total_marks; ?> Total Marks
                </div>
            </div>
        </div>

        <!-- Quiz Statistics -->
        <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
            <h3 class="text-xl font-bold text-navy mb-4">
                <i class="fas fa-chart-bar text-purple mr-2"></i>Quiz Statistics
            </h3>
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                <div class="text-center p-4 bg-blue-50 rounded-lg">
                    <div class="text-2xl font-bold text-blue-600"><?php echo $stats['attempt_count']; ?></div>
                    <div class="text-sm text-gray-600">Attempts</div>
                </div>
                <div class="text-center p-4 bg-green-50 rounded-lg">
                    <div class="text-2xl font-bold text-green-600"><?php echo $stats['attempt_count'] > 0 ? round($stats['avg_score'], 1) . '%' : 'N/A'; ?></div>
                    <div class="text-sm text-gray-600">Avg Score</div>
                </div>
                <div class="text-center p-4 bg-purple-50 rounded-lg">
                    <div class="text-2xl font-bold text-purple-600"><?php echo $stats['attempt_count'] > 0 ? round($stats['highest_score'], 1) . '%' : 'N/A'; ?></div>
                    <div class="text-sm text-gray-600">Highest</div>
                </div>
                <div class="text-center p-4 bg-orange-50 rounded-lg">
                    <div class="text-2xl font-bold text-orange-600"><?php echo $stats['attempt_count'] > 0 ? round($stats['lowest_score'], 1) . '%' : 'N/A'; ?></div>
                    <div class="text-sm text-gray-600">Lowest</div>
                </div>
            </div>
        </div>

        <!-- Questions Preview -->
        <div class="space-y-6">
            <h3 class="text-2xl font-bold text-navy">
                <i class="fas fa-list-check text-purple mr-2"></i>Quiz Questions
            </h3>
            
            <?php if (empty($questions)): ?>
            <div class="bg-white rounded-xl shadow-lg p-12 text-center">
                <i class="fas fa-question-circle text-gray-400 text-6xl mb-4"></i>
                <h4 class="text-xl font-semibold text-gray-600 mb-2">No Questions Yet</h4>
                <p class="text-gray-500">This quiz doesn't have any questions added.</p>
            </div>
            <?php else: ?>
            
            <?php foreach ($questions as $index => $question): ?>
            <div class="bg-white rounded-xl shadow-lg p-6 border-l-4 border-purple-500">
                <div class="flex items-start justify-between mb-4">
                    <div class="flex items-center space-x-3">
                        <div class="w-10 h-10 bg-purple-600 text-white rounded-full flex items-center justify-center font-bold">
                            <?php echo $index + 1; ?>
                        </div>
                        <div>
                            <h4 class="font-bold text-navy text-lg">Question <?php echo $index + 1; ?></h4>
                            <div class="flex items-center space-x-2 mt-1">
                                <?php if ($question['type'] === 'multiple_choice'): ?>
                                <span class="badge-mcq"><i class="fas fa-check-circle mr-1"></i>Multiple Choice</span>
                                <?php else: ?>
                                <span class="badge-short"><i class="fas fa-edit mr-1"></i>Short Answer</span>
                                <?php endif; ?>
                                <span class="text-sm text-gray-600">• <?php echo $question['marks'] ?? 1; ?> mark(s)</span>
                            </div>
                        </div>
                    </div>
                </div>

                <p class="text-gray-700 text-lg mb-4 ml-13"><?php echo nl2br(htmlspecialchars($question['question'])); ?></p>

                <?php if ($question['type'] === 'multiple_choice' && !empty($question['options'])): ?>
                <div class="ml-13 space-y-2">
                    <?php foreach ($question['options'] as $opt_index => $option): ?>
                    <?php if (!empty(trim($option))): ?>
                    <div class="flex items-center p-3 border-2 <?php echo $opt_index == $question['correct_answer'] ? 'border-green-500 bg-green-50' : 'border-gray-200 bg-gray-50'; ?> rounded-lg">
                        <div class="w-6 h-6 rounded-full border-2 <?php echo $opt_index == $question['correct_answer'] ? 'border-green-500 bg-green-100' : 'border-gray-400'; ?> mr-3 flex items-center justify-center">
                            <?php if ($opt_index == $question['correct_answer']): ?>
                            <i class="fas fa-check text-green-600 text-xs"></i>
                            <?php endif; ?>
                        </div>
                        <span class="<?php echo $opt_index == $question['correct_answer'] ? 'font-semibold text-green-700' : 'text-gray-700'; ?>">
                            <?php echo htmlspecialchars($option); ?>
                        </span>
                        <?php if ($opt_index == $question['correct_answer']): ?>
                        <span class="ml-auto text-xs bg-green-600 text-white px-2 py-1 rounded">Correct Answer</span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <div class="ml-13 p-4 bg-gray-50 border border-gray-200 rounded-lg">
                    <p class="text-sm text-gray-600 italic">
                        <i class="fas fa-info-circle mr-2"></i>Students will type their answer here. This question requires manual grading by the teacher.
                    </p>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>