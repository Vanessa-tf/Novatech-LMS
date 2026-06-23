<?php
// mark_quiz_submission.php - Teacher interface for marking student quiz submissions 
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
$db = new Database();
$conn = $db->getConnection();

// Get attempt ID from URL
$attempt_id = isset($_GET['attempt_id']) ? (int)$_GET['attempt_id'] : 0;

if (!$attempt_id) {
    header('Location: assignments.php');
    exit;
}

// Handle marking submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_marking') {
    $teacher_feedback = $_POST['teacher_feedback'] ?? '';
    $question_marks = [];
    $final_score = 0;
    
    // Process individual question marks
    if (isset($_POST['question_marks']) && is_array($_POST['question_marks'])) {
        foreach ($_POST['question_marks'] as $q_index => $mark) {
            $question_marks[$q_index] = (int)$mark;
            $final_score += (int)$mark;
        }
    }
    
    // Calculate final percentage
    $stmt = $conn->prepare("
        SELECT quiz_content 
        FROM course_content 
        WHERE id = (SELECT content_id FROM lockdown_quiz_attempts WHERE id = ?)
    ");
    $stmt->execute([$attempt_id]);
    $content = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $total_marks = 0;
    if ($content && !empty($content['quiz_content'])) {
        $questions = json_decode($content['quiz_content'], true);
        foreach ($questions as $q) {
            $total_marks += ($q['marks'] ?? 1);
        }
    }
    
    $final_percentage = $total_marks > 0 ? ($final_score / $total_marks) * 100 : 0;
    
    // Update the attempt with marking
    $stmt = $conn->prepare("
        UPDATE lockdown_quiz_attempts 
        SET teacher_feedback = ?,
            teacher_marks = ?,
            final_score = ?,
            final_percentage = ?,
            grading_status = 'graded',
            graded_at = NOW(),
            graded_by = ?
        WHERE id = ?
    ");
    
    $teacher_marks_json = json_encode($question_marks);
    $teacher_id = $_SESSION['user_id'];
    
    if ($stmt->execute([
        $teacher_feedback, 
        $teacher_marks_json, 
        $final_score, 
        $final_percentage,
        $teacher_id,
        $attempt_id
    ])) {
        $_SESSION['success_message'] = "Quiz marked successfully!";
        header("Location: mark_quiz_submission.php?attempt_id=" . $attempt_id);
        exit;
    } else {
        $error_message = "Error marking quiz. Please try again.";
    }
}

// Fetch the quiz attempt details
$stmt = $conn->prepare("
    SELECT 
        qa.*,
        cc.title as quiz_title,
        cc.quiz_content,
        cc.passing_percentage,
        s.first_name as student_first_name,
        s.surname as student_surname,
        s.email as student_email
    FROM lockdown_quiz_attempts qa
    JOIN course_content cc ON qa.content_id = cc.id
    JOIN students s ON qa.user_id = s.id
    WHERE qa.id = ?
");

$stmt->execute([$attempt_id]);
$attempt = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$attempt) {
    header('Location: assignments.php');
    exit;
}

// Parse quiz questions and student answers
$questions = json_decode($attempt['quiz_content'], true) ?? [];
$student_answers = json_decode($attempt['student_answers'], true) ?? [];
$existing_marks = !empty($attempt['teacher_marks']) ? json_decode($attempt['teacher_marks'], true) : [];

$total_marks = 0;
foreach ($questions as $q) {
    $total_marks += ($q['marks'] ?? 1);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mark Quiz - <?php echo htmlspecialchars($attempt['quiz_title']); ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        .correct-answer {
            background-color: #d1fae5;
            border-left: 4px solid #10b981;
        }
        .incorrect-answer {
            background-color: #fee2e2;
            border-left: 4px solid #ef4444;
        }
        .partial-answer {
            background-color: #fef3c7;
            border-left: 4px solid #f59e0b;
        }
    </style>
</head>
<body class="bg-gray-50">
    <!-- Header -->
    <div class="bg-indigo-600 text-white p-6 shadow-lg">
        <div class="max-w-7xl mx-auto">
            <div class="flex items-center justify-between">
                <div>
                    <h1 class="text-3xl font-bold mb-2">
                        <i class="fas fa-clipboard-check mr-2"></i>Mark Quiz Submission
                    </h1>
                    <p class="text-indigo-100">
                        <i class="fas fa-book mr-2"></i><?php echo htmlspecialchars($attempt['quiz_title']); ?>
                    </p>
                </div>
                <a href="view_quiz_submissions.php" class="bg-white text-indigo-600 px-6 py-3 rounded-lg hover:bg-indigo-50 transition font-medium">
                    <i class="fas fa-arrow-left mr-2"></i>Back to Submissions
                </a>
            </div>
        </div>
    </div>

    <div class="max-w-7xl mx-auto p-6">
        <?php if (isset($_SESSION['success_message'])): ?>
        <div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-6 rounded-lg">
            <div class="flex items-center">
                <i class="fas fa-check-circle text-2xl mr-3"></i>
                <p class="font-medium"><?php echo $_SESSION['success_message']; unset($_SESSION['success_message']); ?></p>
            </div>
        </div>
        <?php endif; ?>

        <?php if (isset($error_message)): ?>
        <div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-6 rounded-lg">
            <div class="flex items-center">
                <i class="fas fa-exclamation-circle text-2xl mr-3"></i>
                <p class="font-medium"><?php echo $error_message; ?></p>
            </div>
        </div>
        <?php endif; ?>

        <!-- Student Info Card -->
        <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
            <h2 class="text-xl font-bold text-gray-800 mb-4">
                <i class="fas fa-user-graduate mr-2 text-indigo-600"></i>Student Information
            </h2>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div class="bg-gray-50 p-4 rounded-lg">
                    <p class="text-sm text-gray-600 mb-1">Student Name</p>
                    <p class="font-semibold text-gray-800">
                        <?php echo htmlspecialchars(($attempt['student_first_name'] ?? '') . ' ' . ($attempt['student_surname'] ?? '')); ?>
                    </p>
                </div>
                <div class="bg-gray-50 p-4 rounded-lg">
                    <p class="text-sm text-gray-600 mb-1">Submission Date</p>
                    <p class="font-semibold text-gray-800">
                        <?php echo date('M j, Y g:i A', strtotime($attempt['submitted_at'])); ?>
                    </p>
                </div>
                <div class="bg-gray-50 p-4 rounded-lg">
                    <p class="text-sm text-gray-600 mb-1">Auto Score</p>
                    <p class="font-semibold text-gray-800">
                        <?php echo $attempt['score']; ?>/<?php echo $total_marks; ?>
                        (<?php echo number_format($attempt['percentage'], 1); ?>%)
                    </p>
                </div>
            </div>
            
            <?php if ($attempt['violations'] > 0): ?>
            <div class="mt-4 bg-orange-50 border-l-4 border-orange-500 p-4 rounded">
                <p class="text-orange-800">
                    <i class="fas fa-exclamation-triangle mr-2"></i>
                    <strong>Warning:</strong> This student had <?php echo $attempt['violations']; ?> violation(s) during the quiz.
                </p>
            </div>
            <?php endif; ?>

            <?php if ($attempt['grading_status'] === 'graded'): ?>
            <div class="mt-4 bg-green-50 border-l-4 border-green-500 p-4 rounded">
                <p class="text-green-800">
                    <i class="fas fa-check-circle mr-2"></i>
                    <strong>Status:</strong> This quiz has been graded
                    <?php if ($attempt['graded_at']): ?>
                        on <?php echo date('M j, Y g:i A', strtotime($attempt['graded_at'])); ?>
                    <?php endif; ?>
                </p>
                <?php if ($attempt['final_score'] !== null): ?>
                <p class="text-green-700 mt-2">
                    <strong>Final Score:</strong> <?php echo $attempt['final_score']; ?>/<?php echo $total_marks; ?>
                    (<?php echo number_format($attempt['final_percentage'], 1); ?>%)
                </p>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- Marking Form -->
        <form method="POST" action="" id="markingForm">
            <input type="hidden" name="action" value="submit_marking">

            <!-- Questions and Answers -->
            <div class="space-y-6 mb-6">
                <?php foreach ($questions as $index => $question): ?>
                    <?php
                    $student_answer = $student_answers[$index] ?? '';
                    $correct_answer = $question['correct_answer'] ?? '';
                    $question_type = $question['type'] ?? 'multiple_choice';
                    $question_marks = $question['marks'] ?? 1;
                    
                    // Handle different question types
                    if ($question_type === 'short_answer' || $correct_answer === 'TEACHER_GRADED') {
                        $is_correct = null; // Needs manual grading
                        $existing_mark = $existing_marks[$index] ?? 0;
                    } else {
                        $is_correct = strtolower(trim($student_answer)) === strtolower(trim($correct_answer));
                        $existing_mark = $existing_marks[$index] ?? ($is_correct ? $question_marks : 0);
                    }
                    
                    $card_class = 'bg-white rounded-xl shadow-lg p-6';
                    if ($is_correct === true) {
                        $card_class .= ' border-l-4 border-green-500';
                    } elseif ($is_correct === false) {
                        $card_class .= ' border-l-4 border-red-500';
                    } else {
                        $card_class .= ' border-l-4 border-orange-500'; // Needs grading
                    }
                    ?>
                    
                    <div class="<?php echo $card_class; ?>">
                        <div class="flex justify-between items-start mb-4">
                            <div>
                                <h3 class="text-lg font-bold text-gray-800">
                                    Question <?php echo $index + 1; ?>
                                    <span class="text-sm font-normal text-gray-600">(<?php echo $question_marks; ?> mark<?php echo $question_marks > 1 ? 's' : ''; ?>)</span>
                                </h3>
                                <span class="text-xs px-2 py-1 rounded-full <?php echo $question_type === 'short_answer' ? 'bg-yellow-100 text-yellow-800' : 'bg-blue-100 text-blue-800'; ?>">
                                    <?php echo ucfirst(str_replace('_', ' ', $question_type)); ?>
                                </span>
                            </div>
                            <?php if ($is_correct === true): ?>
                            <span class="px-3 py-1 bg-green-100 text-green-800 rounded-full text-sm font-medium">
                                <i class="fas fa-check-circle mr-1"></i>Auto-Correct
                            </span>
                            <?php elseif ($is_correct === null): ?>
                            <span class="px-3 py-1 bg-yellow-100 text-yellow-800 rounded-full text-sm font-medium">
                                <i class="fas fa-clock mr-1"></i>Needs Grading
                            </span>
                            <?php endif; ?>
                        </div>

                        <div class="mb-4">
                            <p class="text-gray-700 mb-2"><strong>Question:</strong></p>
                            <p class="text-gray-800 bg-gray-50 p-3 rounded"><?php echo nl2br(htmlspecialchars($question['question'])); ?></p>
                        </div>

                        <?php if (!empty($question['options']) && is_array($question['options'])): ?>
                        <div class="mb-4">
                            <p class="text-gray-700 mb-2"><strong>Options:</strong></p>
                            <ul class="list-disc list-inside bg-gray-50 p-3 rounded">
                                <?php foreach ($question['options'] as $opt_index => $option): ?>
                                <li class="text-gray-800 <?php echo $student_answer === $option ? 'font-bold text-blue-700' : ''; ?>">
                                    <?php echo htmlspecialchars($option); ?>
                                    <?php if ($student_answer === $option): ?>
                                        <span class="text-xs text-blue-600">(Selected)</span>
                                    <?php endif; ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                            <?php if ($question_type !== 'short_answer' && $correct_answer !== 'TEACHER_GRADED'): ?>
                            <div class="bg-green-50 p-4 rounded-lg">
                                <p class="text-sm font-semibold text-green-800 mb-2">
                                    <i class="fas fa-check mr-1"></i>Correct Answer:
                                </p>
                                <p class="text-gray-800 font-medium"><?php echo htmlspecialchars($correct_answer); ?></p>
                            </div>
                            <?php endif; ?>

                            <div class="<?php echo $is_correct === true ? 'bg-green-50' : ($is_correct === false ? 'bg-red-50' : 'bg-yellow-50'); ?> p-4 rounded-lg">
                                <p class="text-sm font-semibold <?php echo $is_correct === true ? 'text-green-800' : ($is_correct === false ? 'text-red-800' : 'text-yellow-800'); ?> mb-2">
                                    <i class="fas fa-user mr-1"></i>Student's Answer:
                                </p>
                                <p class="text-gray-800 font-medium">
                                    <?php echo !empty($student_answer) ? nl2br(htmlspecialchars($student_answer)) : '<em class="text-gray-500">No answer provided</em>'; ?>
                                </p>
                            </div>
                        </div>

                        <!-- Manual Marking -->
                        <div class="bg-indigo-50 p-4 rounded-lg">
                            <label class="block text-sm font-semibold text-indigo-900 mb-2">
                                <i class="fas fa-edit mr-1"></i>Assign Marks (0 to <?php echo $question_marks; ?>):
                            </label>
                            <input 
                                type="number" 
                                name="question_marks[<?php echo $index; ?>]" 
                                min="0" 
                                max="<?php echo $question_marks; ?>" 
                                value="<?php echo $existing_mark; ?>"
                                class="w-full px-4 py-2 border border-indigo-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent"
                                required
                            >
                            <p class="text-xs text-indigo-600 mt-1">You can adjust marks for partial credit</p>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Overall Feedback Section -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
                <h3 class="text-xl font-bold text-gray-800 mb-4">
                    <i class="fas fa-comments mr-2 text-indigo-600"></i>Overall Feedback
                </h3>
                <textarea 
                    name="teacher_feedback" 
                    rows="6" 
                    class="w-full px-4 py-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-indigo-500 focus:border-transparent resize-none"
                    placeholder="Provide feedback to help the student understand their performance..."
                ><?php echo htmlspecialchars($attempt['teacher_feedback'] ?? ''); ?></textarea>
                <p class="text-sm text-gray-600 mt-2">
                    <i class="fas fa-info-circle mr-1"></i>This feedback will be visible to the student
                </p>
            </div>

            <!-- Submit Button -->
            <div class="flex gap-4">
                <button 
                    type="submit" 
                    class="flex-1 bg-indigo-600 text-white py-4 px-6 rounded-lg hover:bg-indigo-700 transition font-bold text-lg shadow-lg"
                >
                    <i class="fas fa-check-circle mr-2"></i>
                    <?php echo $attempt['grading_status'] === 'graded' ? 'Update Marking' : 'Submit Marking'; ?>
                </button>
                <a 
                    href="view_quiz_submissions.php" 
                    class="bg-gray-200 text-gray-700 py-4 px-6 rounded-lg hover:bg-gray-300 transition font-bold text-lg"
                >
                    <i class="fas fa-times mr-2"></i>Cancel
                </a>
            </div>
        </form>
    </div>

    <script>
        // Calculate total score in real-time
        function updateTotalScore() {
            let total = 0;
            document.querySelectorAll('input[name^="question_marks"]').forEach(inp => {
                total += parseInt(inp.value) || 0;
            });
            
            // Update a display element if it exists
            const totalDisplay = document.getElementById('totalScore');
            if (totalDisplay) {
                totalDisplay.textContent = total;
            }
            
            console.log('Total marks:', total, '/ <?php echo $total_marks; ?>');
        }

        document.querySelectorAll('input[name^="question_marks"]').forEach(input => {
            input.addEventListener('input', updateTotalScore);
        });

        // Form validation
        document.getElementById('markingForm').addEventListener('submit', function(e) {
            const inputs = document.querySelectorAll('input[name^="question_marks"]');
            let valid = true;

            inputs.forEach(input => {
                const value = parseInt(input.value);
                const max = parseInt(input.max);
                
                if (isNaN(value) || value < 0 || value > max) {
                    valid = false;
                    input.classList.add('border-red-500');
                } else {
                    input.classList.remove('border-red-500');
                }
            });

            if (!valid) {
                e.preventDefault();
                alert('Please ensure all marks are within the valid range (0 to maximum marks for each question)!');
                return false;
            }

            // Confirm submission
            return confirm('Are you sure you want to submit this marking? The student will be able to see your feedback and marks.');
        });

        // Initial calculation
        updateTotalScore();
    </script>
</body>
</html>