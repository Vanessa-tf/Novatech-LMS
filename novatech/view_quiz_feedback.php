<?php
// view_quiz_feedback.php - Student view of quiz results and teacher feedback (PDO FIXED)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'includes/config.php';
require_once 'includes/db.php';
require_once 'models/Course.php';

// Check if user is student
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'student') {
    header('Location: login.php');
    exit;
}

$course = new Course();
$db = new Database();
$conn = $db->getConnection();

// Get attempt ID from URL
$attempt_id = isset($_GET['attempt_id']) ? (int)$_GET['attempt_id'] : 0;

if (!$attempt_id) {
    header('Location: student_quiz_results.php');
    exit;
}

// Fetch the quiz attempt details - ensure it belongs to the logged-in student
$stmt = $conn->prepare("
    SELECT 
        qa.*,
        cc.title as quiz_title,
        cc.quiz_content,
        cc.passing_percentage,
        cd.first_name as teacher_first_name,
        cd.last_name as teacher_last_name
    FROM lockdown_quiz_attempts qa
    JOIN course_content cc ON qa.content_id = cc.id
    LEFT JOIN content_developers cd ON qa.graded_by = cd.id
    WHERE qa.id = ? AND qa.user_id = ?
");

$student_id = $_SESSION['user_id'];
$stmt->execute([$attempt_id, $student_id]);
$attempt = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$attempt) {
    header('Location: student_quiz_results.php');
    exit;
}

// Parse quiz questions and student answers
$questions = json_decode($attempt['quiz_content'], true) ?? [];
$student_answers = json_decode($attempt['student_answers'], true) ?? [];
$teacher_marks = !empty($attempt['teacher_marks']) ? json_decode($attempt['teacher_marks'], true) : [];

$total_marks = 0;
foreach ($questions as $q) {
    $total_marks += ($q['marks'] ?? 1);
}

// Determine which score to use
$display_score = $attempt['grading_status'] === 'graded' ? ($attempt['final_score'] ?? $attempt['score']) : $attempt['score'];
$display_percentage = $attempt['grading_status'] === 'graded' ? ($attempt['final_percentage'] ?? $attempt['percentage']) : $attempt['percentage'];
$has_passed = $display_percentage >= ($attempt['passing_percentage'] ?? 50);

// Create teacher name
$teacher_name = '';
if ($attempt['teacher_first_name'] || $attempt['teacher_last_name']) {
    $teacher_name = trim(($attempt['teacher_first_name'] ?? '') . ' ' . ($attempt['teacher_last_name'] ?? ''));
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quiz Results - <?php echo htmlspecialchars($attempt['quiz_title']); ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .fade-in {
            animation: fadeIn 0.5s ease-out;
        }
        .question-card {
            transition: all 0.3s ease;
        }
        .question-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
        }
    </style>
</head>
<body class="bg-gradient-to-br from-indigo-50 to-purple-50 min-h-screen">
    <!-- Header -->
    <div class="bg-gradient-to-r from-indigo-600 to-purple-600 text-white p-8 shadow-2xl">
        <div class="max-w-7xl mx-auto">
            <div class="flex items-center justify-between mb-4">
                <h1 class="text-4xl font-bold">
                    <i class="fas fa-clipboard-list mr-3"></i>Quiz Results & Feedback
                </h1>
                <a href="student_quiz_results.php" class="bg-white text-indigo-600 px-6 py-3 rounded-lg hover:bg-indigo-50 transition font-semibold shadow-lg">
                    <i class="fas fa-arrow-left mr-2"></i>Back to Results
                </a>
            </div>
            <p class="text-xl text-indigo-100">
                <i class="fas fa-book mr-2"></i><?php echo htmlspecialchars($attempt['quiz_title']); ?>
            </p>
        </div>
    </div>

    <div class="max-w-7xl mx-auto p-6">
        <!-- Score Summary Card -->
        <div class="bg-white rounded-2xl shadow-2xl p-8 mb-8 fade-in">
            <div class="text-center mb-6">
                <div class="inline-block p-6 rounded-full <?php echo $has_passed ? 'bg-green-100' : 'bg-red-100'; ?> mb-4">
                    <i class="fas fa-<?php echo $has_passed ? 'check-circle' : 'times-circle'; ?> text-6xl <?php echo $has_passed ? 'text-green-600' : 'text-red-600'; ?>"></i>
                </div>
                <h2 class="text-3xl font-bold <?php echo $has_passed ? 'text-green-600' : 'text-red-600'; ?> mb-2">
                    <?php echo $has_passed ? 'Congratulations!' : 'Keep Trying!'; ?>
                </h2>
                <p class="text-gray-600 text-lg">
                    <?php echo $has_passed ? 'You passed this quiz!' : 'You can retake the quiz to improve your score.'; ?>
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-4 gap-6">
                <div class="bg-indigo-50 p-6 rounded-xl text-center">
                    <p class="text-sm text-indigo-600 font-semibold mb-2">Your Score</p>
                    <p class="text-4xl font-bold text-indigo-700"><?php echo $display_score; ?></p>
                    <p class="text-sm text-gray-600 mt-1">out of <?php echo $total_marks; ?> marks</p>
                </div>

                <div class="bg-purple-50 p-6 rounded-xl text-center">
                    <p class="text-sm text-purple-600 font-semibold mb-2">Percentage</p>
                    <p class="text-4xl font-bold text-purple-700"><?php echo number_format($display_percentage, 1); ?>%</p>
                    <p class="text-sm text-gray-600 mt-1">required: <?php echo ($attempt['passing_percentage'] ?? 50); ?>%</p>
                </div>

                <div class="bg-blue-50 p-6 rounded-xl text-center">
                    <p class="text-sm text-blue-600 font-semibold mb-2">Status</p>
                    <p class="text-2xl font-bold <?php echo $has_passed ? 'text-green-600' : 'text-red-600'; ?>">
                        <?php echo $has_passed ? 'PASSED' : 'FAILED'; ?>
                    </p>
                    <p class="text-sm text-gray-600 mt-1">
                        <?php echo $attempt['grading_status'] === 'graded' ? 'Teacher Graded' : ($attempt['grading_status'] === 'pending' ? 'Pending Grading' : 'Auto-Graded'); ?>
                    </p>
                </div>

                <div class="bg-orange-50 p-6 rounded-xl text-center">
                    <p class="text-sm text-orange-600 font-semibold mb-2">Submitted</p>
                    <p class="text-lg font-bold text-orange-700">
                        <?php echo date('M j, Y', strtotime($attempt['submitted_at'])); ?>
                    </p>
                    <p class="text-sm text-gray-600 mt-1">
                        <?php echo date('g:i A', strtotime($attempt['submitted_at'])); ?>
                    </p>
                </div>
            </div>

            <?php if ($attempt['violations'] > 0): ?>
            <div class="mt-6 bg-orange-100 border-l-4 border-orange-500 p-4 rounded-lg">
                <p class="text-orange-800 font-medium">
                    <i class="fas fa-exclamation-triangle mr-2"></i>
                    You had <?php echo $attempt['violations']; ?> violation(s) during this quiz. This may affect your score.
                </p>
            </div>
            <?php endif; ?>

            <?php if ($attempt['grading_status'] === 'pending'): ?>
            <div class="mt-6 bg-yellow-100 border-l-4 border-yellow-500 p-4 rounded-lg">
                <p class="text-yellow-800 font-medium">
                    <i class="fas fa-clock mr-2"></i>
                    Your quiz is pending teacher review. You will be notified when grading is complete.
                </p>
            </div>
            <?php endif; ?>

            <?php if ($attempt['grading_status'] === 'graded' && !empty($attempt['teacher_feedback'])): ?>
            <div class="mt-6 bg-indigo-50 border-l-4 border-indigo-500 p-6 rounded-lg">
                <div class="flex items-start">
                    <div class="flex-shrink-0">
                        <i class="fas fa-user-tie text-3xl text-indigo-600 mr-4"></i>
                    </div>
                    <div class="flex-1">
                        <h3 class="text-xl font-bold text-indigo-900 mb-3">
                            Teacher's Feedback
                            <?php if ($teacher_name): ?>
                                <span class="text-sm font-normal text-indigo-600">
                                    by <?php echo htmlspecialchars($teacher_name); ?>
                                </span>
                            <?php endif; ?>
                        </h3>
                        <p class="text-gray-700 leading-relaxed whitespace-pre-wrap"><?php echo nl2br(htmlspecialchars($attempt['teacher_feedback'])); ?></p>
                        <?php if ($attempt['graded_at']): ?>
                        <p class="text-sm text-indigo-600 mt-3">
                            <i class="fas fa-clock mr-1"></i>
                            Graded on <?php echo date('M j, Y g:i A', strtotime($attempt['graded_at'])); ?>
                        </p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Questions Review -->
        <div class="mb-8">
            <h2 class="text-2xl font-bold text-gray-800 mb-6">
                <i class="fas fa-list-check mr-2 text-indigo-600"></i>Detailed Review
            </h2>

            <div class="space-y-6">
                <?php foreach ($questions as $index => $question): ?>
                    <?php
                    $student_answer = $student_answers[$index] ?? '';
                    $correct_answer = $question['correct_answer'] ?? '';
                    $question_type = $question['type'] ?? 'multiple_choice';
                    $question_marks = $question['marks'] ?? 1;
                    
                    // Check if teacher graded this question
                    if ($attempt['grading_status'] === 'graded' && isset($teacher_marks[$index])) {
                        $earned_marks = $teacher_marks[$index];
                    } else {
                        // Auto-grading logic
                        if ($question_type === 'short_answer' || $correct_answer === 'TEACHER_GRADED') {
                            $earned_marks = 0; // Will be graded by teacher
                        } else {
                            $is_correct = strtolower(trim($student_answer)) === strtolower(trim($correct_answer));
                            $earned_marks = $is_correct ? $question_marks : 0;
                        }
                    }
                    
                    $is_fully_correct = $earned_marks == $question_marks;
                    $is_partially_correct = $earned_marks > 0 && $earned_marks < $question_marks;
                    $is_incorrect = $earned_marks == 0;
                    
                    // Determine card styling
                    if ($question_type === 'short_answer' && $attempt['grading_status'] === 'pending') {
                        $border_color = 'border-yellow-500';
                        $badge_color = 'bg-yellow-100 text-yellow-800';
                        $icon = 'clock';
                        $icon_color = 'text-yellow-600';
                    } elseif ($is_fully_correct) {
                        $border_color = 'border-green-500';
                        $badge_color = 'bg-green-100 text-green-800';
                        $icon = 'check-circle';
                        $icon_color = 'text-green-600';
                    } elseif ($is_partially_correct) {
                        $border_color = 'border-yellow-500';
                        $badge_color = 'bg-yellow-100 text-yellow-800';
                        $icon = 'star-half-alt';
                        $icon_color = 'text-yellow-600';
                    } else {
                        $border_color = 'border-red-500';
                        $badge_color = 'bg-red-100 text-red-800';
                        $icon = 'times-circle';
                        $icon_color = 'text-red-600';
                    }
                    ?>
                    
                    <div class="question-card bg-white rounded-xl shadow-lg border-l-4 <?php echo $border_color; ?> p-6 fade-in">
                        <div class="flex justify-between items-start mb-4">
                            <div>
                                <h3 class="text-xl font-bold text-gray-800">
                                    <i class="fas fa-question-circle mr-2 text-indigo-600"></i>
                                    Question <?php echo $index + 1; ?>
                                </h3>
                                <span class="text-xs px-2 py-1 rounded-full mt-1 inline-block <?php echo $question_type === 'short_answer' ? 'bg-purple-100 text-purple-800' : 'bg-blue-100 text-blue-800'; ?>">
                                    <?php echo ucfirst(str_replace('_', ' ', $question_type)); ?>
                                </span>
                            </div>
                            <div class="flex items-center gap-3">
                                <span class="<?php echo $badge_color; ?> px-4 py-2 rounded-full text-sm font-bold">
                                    <i class="fas fa-<?php echo $icon; ?> mr-1"></i>
                                    <?php 
                                    if ($question_type === 'short_answer' && $attempt['grading_status'] === 'pending') {
                                        echo 'Pending';
                                    } else {
                                        echo $earned_marks . '/' . $question_marks . ' marks';
                                    }
                                    ?>
                                </span>
                            </div>
                        </div>

                        <div class="mb-4 bg-gray-50 p-4 rounded-lg">
                            <p class="text-gray-700 font-medium mb-2">
                                <i class="fas fa-quote-left mr-2 text-gray-400"></i>Question:
                            </p>
                            <p class="text-gray-800 leading-relaxed"><?php echo nl2br(htmlspecialchars($question['question'])); ?></p>
                        </div>

                        <?php if (!empty($question['options']) && is_array($question['options'])): ?>
                        <div class="mb-4 bg-gray-50 p-4 rounded-lg">
                            <p class="text-gray-700 font-medium mb-2">
                                <i class="fas fa-list mr-2 text-gray-400"></i>Options:
                            </p>
                            <ul class="space-y-2">
                                <?php foreach ($question['options'] as $opt_index => $option): ?>
                                <li class="flex items-start">
                                    <span class="inline-block w-6 h-6 bg-indigo-100 text-indigo-600 rounded-full text-center font-semibold text-sm mr-2 flex-shrink-0 leading-6 
                                        <?php echo $student_answer === $option ? 'bg-blue-500 text-white' : ''; ?>">
                                        <?php echo chr(65 + $opt_index); ?>
                                    </span>
                                    <span class="text-gray-800 <?php echo $student_answer === $option ? 'font-bold text-blue-700' : ''; ?>">
                                        <?php echo htmlspecialchars($option); ?>
                                        <?php if ($student_answer === $option): ?>
                                            <span class="text-xs text-blue-600 ml-2">(Your Choice)</span>
                                        <?php endif; ?>
                                    </span>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <?php if ($question_type !== 'short_answer' && $correct_answer !== 'TEACHER_GRADED'): ?>
                            <div class="bg-green-50 border-l-4 border-green-500 p-4 rounded-lg">
                                <p class="text-sm font-bold text-green-800 mb-2">
                                    <i class="fas fa-check-double mr-1"></i>Correct Answer:
                                </p>
                                <p class="text-gray-800 font-semibold text-lg"><?php echo htmlspecialchars($correct_answer); ?></p>
                            </div>
                            <?php endif; ?>

                            <div class="<?php echo $is_fully_correct ? 'bg-green-50 border-green-500' : ($is_partially_correct ? 'bg-yellow-50 border-yellow-500' : 'bg-red-50 border-red-500'); ?> border-l-4 p-4 rounded-lg">
                                <p class="text-sm font-bold <?php echo $is_fully_correct ? 'text-green-800' : ($is_partially_correct ? 'text-yellow-800' : 'text-red-800'); ?> mb-2">
                                    <i class="fas fa-user-edit mr-1"></i>Your Answer:
                                </p>
                                <p class="text-gray-800 font-semibold text-lg">
                                    <?php echo !empty($student_answer) ? nl2br(htmlspecialchars($student_answer)) : '<em class="text-gray-500">No answer provided</em>'; ?>
                                </p>
                            </div>
                        </div>

                        <?php if ($is_partially_correct): ?>
                        <div class="mt-4 bg-yellow-50 border-l-4 border-yellow-500 p-3 rounded">
                            <p class="text-yellow-800 text-sm">
                                <i class="fas fa-info-circle mr-1"></i>
                                <strong>Partial Credit:</strong> Your teacher awarded you partial marks for this answer.
                            </p>
                        </div>
                        <?php endif; ?>

                        <?php if ($question_type === 'short_answer' && $attempt['grading_status'] === 'pending'): ?>
                        <div class="mt-4 bg-blue-50 border-l-4 border-blue-500 p-3 rounded">
                            <p class="text-blue-800 text-sm">
                                <i class="fas fa-clock mr-1"></i>
                                <strong>Pending Review:</strong> This answer will be graded by your teacher.
                            </p>
                        </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Action Buttons -->
        <div class="bg-white rounded-xl shadow-lg p-6">
            <div class="flex flex-wrap gap-4 justify-center">
                <a href="student_quiz_results.php" class="flex-1 max-w-md bg-indigo-600 text-white py-4 px-6 rounded-lg hover:bg-indigo-700 transition font-bold text-center shadow-lg">
                    <i class="fas fa-list mr-2"></i>View All Quiz Results
                </a>
                <?php if (!$has_passed && $attempt['grading_status'] !== 'pending'): ?>
                
                <?php endif; ?>
                <a href="student-dashboard.php" class="bg-gray-200 text-gray-700 py-4 px-6 rounded-lg hover:bg-gray-300 transition font-bold">
                    <i class="fas fa-home mr-2"></i>Dashboard
                </a>
            </div>
        </div>
    </div>

    <script>
        // Add fade-in animation to elements as they come into view
        const observerOptions = {
            threshold: 0.1,
            rootMargin: '0px 0px -100px 0px'
        };

        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('fade-in');
                }
            });
        }, observerOptions);

        document.querySelectorAll('.question-card').forEach(card => {
            observer.observe(card);
        });

        // Print functionality
        function printResults() {
            window.print();
        }
    </script>
</body>
</html>