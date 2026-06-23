<?php
// student_mock_exam_results.php - View detailed mock exam results with teacher feedback
session_start();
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

// Get attempt_id from URL
$attempt_id = isset($_GET['attempt_id']) ? (int)$_GET['attempt_id'] : 0;

if (!$attempt_id) {
    $_SESSION['error_message'] = "No attempt ID provided";
    header("Location: student-dashboard.php");
    exit();
}

try {
    // Fetch attempt details with exam and course info
    $stmt = $pdo->prepare("
        SELECT 
            mea.*,
            me.title as exam_title,
            me.description as exam_description,
            me.questions,
            me.duration,
            me.marking_type,
            c.course_name,
            c.id as course_id,
            t.first_name as teacher_first_name,
            t.last_name as teacher_last_name
        FROM mock_exam_attempts mea
        JOIN mock_exams me ON mea.exam_id = me.id
        LEFT JOIN courses c ON me.course_id = c.id
        LEFT JOIN users t ON mea.graded_by = t.id
        WHERE mea.id = ? AND mea.user_id = ?
    ");
    $stmt->execute([$attempt_id, $user_id]);
    $attempt = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$attempt) {
        $_SESSION['error_message'] = "Exam attempt not found or you don't have permission to view it.";
        header("Location: student-dashboard.php");
        exit();
    }

    // Decode JSON data - handle null values for PHP 8.1+
    $questions = !empty($attempt['questions']) ? json_decode($attempt['questions'], true) : [];
    $student_answers = !empty($attempt['answers']) ? json_decode($attempt['answers'], true) : [];
    $teacher_marks = !empty($attempt['teacher_marks']) ? json_decode($attempt['teacher_marks'], true) : [];
    $question_feedback = !empty($attempt['question_feedback']) ? json_decode($attempt['question_feedback'], true) : [];
    
    // Ensure arrays
    if (!is_array($questions)) $questions = [];
    if (!is_array($student_answers)) $student_answers = [];
    if (!is_array($teacher_marks)) $teacher_marks = [];
    if (!is_array($question_feedback)) $question_feedback = [];

    // Calculate statistics
    $total_questions = count($questions);
    $total_marks = 0;
    $mcq_questions = 0;
    $short_answer_questions = 0;
    
    foreach ($questions as $q) {
        $marks = (int)($q['marks'] ?? 1);
        $total_marks += $marks;
        
        $type = strtolower($q['type'] ?? '');
        if ($type === 'multiple_choice' || $type === 'mcq') {
            $mcq_questions++;
        } else {
            $short_answer_questions++;
        }
    }

    $final_score = $attempt['final_score'] ?? $attempt['score'] ?? 0;
    $percentage = $total_marks > 0 ? round(($final_score / $total_marks) * 100, 1) : 0;
    
    $time_taken_seconds = 0;
    if ($attempt['start_time'] && $attempt['completed_at']) {
        $start = new DateTime($attempt['start_time']);
        $end = new DateTime($attempt['completed_at']);
        $time_taken_seconds = $end->getTimestamp() - $start->getTimestamp();
    }
    
    $time_taken_minutes = floor($time_taken_seconds / 60);
    $time_taken_remaining = $time_taken_seconds % 60;
    $formatted_time = $time_taken_minutes > 0 ? "{$time_taken_minutes}m {$time_taken_remaining}s" : "{$time_taken_remaining}s";

    // Determine grade and status
    $grade_info = [
        'class' => '',
        'text' => '',
        'icon' => ''
    ];
    
    if ($percentage >= 80) {
        $grade_info = ['class' => 'bg-green-500', 'text' => 'Excellent', 'icon' => 'fa-trophy'];
    } elseif ($percentage >= 70) {
        $grade_info = ['class' => 'bg-blue-500', 'text' => 'Good', 'icon' => 'fa-thumbs-up'];
    } elseif ($percentage >= 50) {
        $grade_info = ['class' => 'bg-yellow-500', 'text' => 'Pass', 'icon' => 'fa-check'];
    } else {
        $grade_info = ['class' => 'bg-red-500', 'text' => 'Needs Improvement', 'icon' => 'fa-redo'];
    }

} catch (PDOException $e) {
    error_log("Error fetching mock exam results: " . $e->getMessage());
    $_SESSION['error_message'] = "Error loading exam results.";
    header("Location: student-dashboard.php");
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mock Exam Results - <?php echo htmlspecialchars($attempt['exam_title']); ?></title>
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
        
        @keyframes slideDown {
            from {
                transform: translateY(-20px);
                opacity: 0;
            }
            to {
                transform: translateY(0);
                opacity: 1;
            }
        }
        
        .slide-down {
            animation: slideDown 0.4s ease-out;
        }
        
        .question-card {
            transition: all 0.3s ease;
            border-left: 4px solid transparent;
        }
        
        .question-card.mcq {
            border-left-color: #3b82f6;
        }
        
        .question-card.short-answer {
            border-left-color: #f59e0b;
        }
        
        .question-card:hover {
            box-shadow: 0 8px 16px rgba(0,0,0,0.1);
            transform: translateY(-2px);
        }
        
        .correct-answer {
            background-color: #d1fae5;
            border: 2px solid #059669;
        }
        
        .incorrect-answer {
            background-color: #fee2e2;
            border: 2px solid #dc2626;
        }
        
        .student-answer {
            background-color: #dbeafe;
            border: 2px solid #3b82f6;
        }
        
        .score-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 16px;
            border-radius: 9999px;
            font-weight: 600;
        }
        
        @keyframes fillProgress {
            from { width: 0%; }
            to { width: var(--progress-width); }
        }
        
        .progress-bar {
            animation: fillProgress 1.5s ease-out;
        }
    </style>
</head>
<body class="bg-beige">
    <header class="bg-white shadow-md">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center space-x-4">
                    <a href="course-content.php?course=<?php echo urlencode($attempt['course_name']); ?>" class="text-gray-600 hover:text-navy">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Course
                    </a>
                    <div class="border-l border-gray-300 h-6"></div>
                    <h1 class="text-xl font-bold text-navy">Mock Exam Results</h1>
                </div>
                <div class="w-8 h-8 bg-purple-600 rounded-full flex items-center justify-center">
                    <span class="text-white font-bold text-sm"><?php echo htmlspecialchars($initials); ?></span>
                </div>
            </div>
        </div>
    </header>

    <main class="container mx-auto px-6 py-8 max-w-6xl">
        <!-- Header Card with Score -->
        <div class="bg-gradient-to-r from-purple-600 to-indigo-600 rounded-xl shadow-2xl p-8 mb-8 text-white slide-down">
            <div class="flex flex-col md:flex-row items-center justify-between gap-6">
                <div class="flex-1">
                    <div class="flex items-center gap-3 mb-3">
                        <i class="fas fa-clipboard-check text-4xl"></i>
                        <h1 class="text-3xl font-bold"><?php echo htmlspecialchars($attempt['exam_title']); ?></h1>
                    </div>
                    <p class="text-purple-100 mb-2">
                        <i class="fas fa-book mr-2"></i><?php echo htmlspecialchars($attempt['course_name']); ?>
                    </p>
                    <?php if (!empty($attempt['exam_description'])): ?>
                    <p class="text-purple-100 text-sm"><?php echo htmlspecialchars($attempt['exam_description']); ?></p>
                    <?php endif; ?>
                </div>
                
                <div class="text-center bg-white bg-opacity-20 rounded-xl p-6 min-w-[200px]">
                    <div class="text-6xl font-bold mb-2"><?php echo $percentage; ?>%</div>
                    <div class="text-xl font-semibold mb-3">
                        <?php echo $final_score; ?> / <?php echo $total_marks; ?> marks
                    </div>
                    <span class="score-badge <?php echo $grade_info['class']; ?> text-white">
                        <i class="fas <?php echo $grade_info['icon']; ?>"></i>
                        <?php echo $grade_info['text']; ?>
                    </span>
                </div>
            </div>
            
            <div class="mt-6 bg-white bg-opacity-10 rounded-full h-4 overflow-hidden">
                <div class="progress-bar h-full <?php echo $grade_info['class']; ?> rounded-full" 
                     style="--progress-width: <?php echo $percentage; ?>%; width: <?php echo $percentage; ?>%;">
                </div>
            </div>
        </div>

        <!-- Stats Cards -->
        <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
            <div class="bg-white rounded-xl shadow-lg p-6">
                <div class="flex items-center justify-between mb-2">
                    <i class="fas fa-clipboard-list text-purple-600 text-2xl"></i>
                    <span class="text-3xl font-bold text-navy"><?php echo $total_questions; ?></span>
                </div>
                <p class="text-gray-600 text-sm">Total Questions</p>
            </div>
            
            <div class="bg-white rounded-xl shadow-lg p-6">
                <div class="flex items-center justify-between mb-2">
                    <i class="fas fa-clock text-blue-600 text-2xl"></i>
                    <span class="text-3xl font-bold text-navy"><?php echo $formatted_time; ?></span>
                </div>
                <p class="text-gray-600 text-sm">Time Taken</p>
            </div>
            
            <div class="bg-white rounded-xl shadow-lg p-6">
                <div class="flex items-center justify-between mb-2">
                    <i class="fas fa-calendar-check text-green-600 text-2xl"></i>
                    <span class="text-lg font-bold text-navy"><?php echo date('M j, Y', strtotime($attempt['completed_at'])); ?></span>
                </div>
                <p class="text-gray-600 text-sm">Completed On</p>
            </div>
            
            <div class="bg-white rounded-xl shadow-lg p-6">
                <div class="flex items-center justify-between mb-2">
                    <i class="fas fa-<?php echo $attempt['marking_status'] === 'graded' ? 'check-circle text-green-600' : 'hourglass-half text-orange-600'; ?> text-2xl"></i>
                    <span class="text-sm font-bold text-navy uppercase"><?php echo htmlspecialchars($attempt['marking_status']); ?></span>
                </div>
                <p class="text-gray-600 text-sm">Grading Status</p>
            </div>
        </div>

        <!-- Teacher Feedback (if graded) -->
        <?php if ($attempt['marking_status'] === 'graded' && !empty($attempt['teacher_feedback'])): ?>
        <div class="bg-white rounded-xl shadow-lg p-6 mb-8 slide-down">
            <div class="flex items-start gap-4">
                <div class="w-12 h-12 bg-gold rounded-full flex items-center justify-center flex-shrink-0">
                    <i class="fas fa-user-tie text-navy text-xl"></i>
                </div>
                <div class="flex-1">
                    <div class="flex items-center gap-2 mb-3">
                        <h3 class="text-lg font-bold text-navy">Teacher Feedback</h3>
                        <?php if (!empty($attempt['teacher_first_name'])): ?>
                        <span class="text-sm text-gray-600">
                            from <?php echo htmlspecialchars($attempt['teacher_first_name'] . ' ' . $attempt['teacher_last_name']); ?>
                        </span>
                        <?php endif; ?>
                        <?php if ($attempt['graded_at']): ?>
                        <span class="text-xs text-gray-500 ml-auto">
                            <?php echo date('M j, Y g:i A', strtotime($attempt['graded_at'])); ?>
                        </span>
                        <?php endif; ?>
                    </div>
                    <div class="bg-yellow-50 border-l-4 border-gold rounded-lg p-4">
                        <p class="text-navy whitespace-pre-wrap"><?php echo htmlspecialchars($attempt['teacher_feedback']); ?></p>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Detailed Question Breakdown -->
        <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
            <h2 class="text-2xl font-bold text-navy mb-6 flex items-center">
                <i class="fas fa-list-ol text-gold mr-3"></i>
                Detailed Answer Review
            </h2>

            <div class="space-y-6">
                <?php 
                $question_number = 1;
                foreach ($questions as $index => $question): 
                    $q_type = strtolower($question['type'] ?? '');
                    $is_mcq = ($q_type === 'multiple_choice' || $q_type === 'mcq');
                    $q_marks = (int)($question['marks'] ?? 1);
                    $student_ans = $student_answers[$index] ?? '';
                    $awarded_marks = 0;
                    
                    if ($is_mcq) {
                        $correct_ans = $question['correct_answer'] ?? '';
                        $is_correct = ($student_ans == $correct_ans || $student_ans === $correct_ans);
                        $awarded_marks = $is_correct ? $q_marks : 0;
                    } else {
                        $awarded_marks = $teacher_marks[$index] ?? 0;
                    }
                    
                    $q_feedback = $question_feedback[$index] ?? '';
                ?>
                
                <div class="question-card bg-gray-50 rounded-xl p-6 border-2 border-gray-200 <?php echo $is_mcq ? 'mcq' : 'short-answer'; ?>">
                    <div class="flex items-start justify-between mb-4">
                        <div class="flex items-center gap-3">
                            <span class="w-10 h-10 bg-navy text-white rounded-full flex items-center justify-center font-bold">
                                <?php echo $question_number; ?>
                            </span>
                            <div>
                                <span class="px-3 py-1 <?php echo $is_mcq ? 'bg-blue-100 text-blue-800' : 'bg-orange-100 text-orange-800'; ?> rounded-full text-xs font-semibold">
                                    <i class="fas fa-<?php echo $is_mcq ? 'check-circle' : 'pen'; ?> mr-1"></i>
                                    <?php echo $is_mcq ? 'Multiple Choice' : 'Short Answer'; ?>
                                </span>
                            </div>
                        </div>
                        <div class="text-right">
                            <div class="text-2xl font-bold <?php echo $awarded_marks >= $q_marks * 0.7 ? 'text-green-600' : ($awarded_marks >= $q_marks * 0.5 ? 'text-yellow-600' : 'text-red-600'); ?>">
                                <?php echo $awarded_marks; ?>/<?php echo $q_marks; ?>
                            </div>
                            <span class="text-xs text-gray-600">marks</span>
                        </div>
                    </div>

                    <p class="text-lg text-navy font-semibold mb-4"><?php echo htmlspecialchars($question['question']); ?></p>

                    <?php if ($is_mcq): ?>
                        <!-- Multiple Choice Options -->
                        <div class="space-y-2 mb-4">
                            <?php 
                            $options = $question['options'] ?? [];
                            $correct_answer = $question['correct_answer'] ?? '';
                            
                            foreach ($options as $opt_index => $option): 
                                $is_correct_opt = ($correct_answer == $opt_index || $correct_answer === $opt_index);
                                $is_student_choice = ($student_ans == $opt_index || $student_ans === $opt_index);
                                $opt_class = '';
                                
                                if ($is_correct_opt) {
                                    $opt_class = 'correct-answer';
                                } elseif ($is_student_choice) {
                                    $opt_class = 'incorrect-answer';
                                } else {
                                    $opt_class = 'bg-white border-2 border-gray-200';
                                }
                            ?>
                            <div class="p-4 rounded-lg <?php echo $opt_class; ?>">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center">
                                        <span class="font-bold text-lg mr-3"><?php echo chr(65 + $opt_index); ?>.</span>
                                        <span class="text-navy"><?php echo htmlspecialchars($option); ?></span>
                                    </div>
                                    <?php if ($is_correct_opt): ?>
                                        <div class="flex items-center gap-2">
                                            <i class="fas fa-check-circle text-green-600 text-xl"></i>
                                            <span class="text-sm font-semibold text-green-600">Correct Answer</span>
                                        </div>
                                    <?php elseif ($is_student_choice): ?>
                                        <div class="flex items-center gap-2">
                                            <i class="fas fa-times-circle text-red-600 text-xl"></i>
                                            <span class="text-sm font-semibold text-red-600">Your Answer</span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <!-- Short Answer Display -->
                        <div class="mb-4">
                            <label class="block text-sm font-semibold text-gray-700 mb-2">Your Answer:</label>
                            <div class="bg-blue-50 border-2 border-blue-300 rounded-lg p-4">
                                <?php if (!empty($student_ans)): ?>
                                    <p class="text-navy whitespace-pre-wrap"><?php echo htmlspecialchars($student_ans); ?></p>
                                <?php else: ?>
                                    <p class="text-gray-400 italic">No answer provided</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if (!empty($question['answer_key'])): ?>
                        <div class="mb-4">
                            <label class="block text-sm font-semibold text-gray-700 mb-2">Model Answer / Key Points:</label>
                            <div class="bg-green-50 border-2 border-green-300 rounded-lg p-4">
                                <p class="text-navy whitespace-pre-wrap"><?php echo htmlspecialchars($question['answer_key']); ?></p>
                            </div>
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if (!empty($q_feedback)): ?>
                    <div class="bg-yellow-50 border-l-4 border-yellow-500 p-4 rounded mt-4">
                        <p class="text-sm font-semibold text-gray-700 mb-1">
                            <i class="fas fa-comment-dots text-yellow-600 mr-2"></i>
                            Teacher's Feedback on This Question:
                        </p>
                        <p class="text-navy"><?php echo htmlspecialchars($q_feedback); ?></p>
                    </div>
                    <?php endif; ?>
                </div>

                <?php 
                $question_number++;
                endforeach; 
                ?>
            </div>
        </div>

        <!-- Action Buttons -->
        <div class="bg-white rounded-xl shadow-lg p-6">
            <div class="flex flex-col md:flex-row gap-4 justify-between items-center">
                <div>
                    <p class="text-sm text-gray-600 mb-1">Want to improve your score?</p>
                    <p class="text-lg font-semibold text-navy">Practice makes perfect!</p>
                </div>
                <div class="flex gap-3">
                    <a href="course-content.php?course=<?php echo urlencode($attempt['course_name']); ?>" 
                       class="bg-gray-500 text-white px-6 py-3 rounded-lg hover:bg-gray-600 transition font-semibold inline-flex items-center">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Course
                    </a>
                    <a href="mock-exams.php?exam_id=<?php echo $attempt['exam_id']; ?>" 
                       class="bg-purple-600 text-white px-6 py-3 rounded-lg hover:bg-purple-700 transition font-semibold inline-flex items-center">
                        <i class="fas fa-redo mr-2"></i>Retake Exam
                    </a>
                </div>
            </div>
        </div>

        <?php if ($attempt['violations'] > 0): ?>
        <div class="bg-red-50 border-l-4 border-red-500 rounded-lg p-6 mt-6">
            <div class="flex items-center">
                <i class="fas fa-exclamation-triangle text-red-600 text-2xl mr-4"></i>
                <div>
                    <h4 class="text-lg font-bold text-red-800">Academic Integrity Notice</h4>
                    <p class="text-red-700 mt-1">
                        <?php echo $attempt['violations']; ?> violation(s) were detected during this exam.
                        This may include tab switching, window changes, or other suspicious activity.
                    </p>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </main>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            console.log('Mock exam results page loaded successfully');
        });
    </script>
</body>
</html>