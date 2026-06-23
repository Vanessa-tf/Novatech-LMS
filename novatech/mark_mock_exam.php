<?php
// mark_mock_exam.php - Teacher marks individual student submission
session_start();
require_once 'includes/db.php';
require_once 'includes/config.php';

// Check if teacher is logged in
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit();
}

$teacher_id = $_SESSION['user_id'];
$attempt_id = isset($_GET['attempt_id']) ? (int)$_GET['attempt_id'] : 0;

if (!$attempt_id) {
    header("Location: assignments.php");
    exit();
}

// Helper function to calculate deadline urgency
function getDeadlineUrgency($deadline) {
    if (!$deadline) return null;
    
    $now = new DateTime();
    $deadlineDate = new DateTime($deadline);
    $diff = $now->diff($deadlineDate);
    
    $hoursRemaining = ($diff->days * 24) + $diff->h;
    
    if ($deadlineDate < $now) {
        return [
            'status' => 'overdue', 
            'class' => 'bg-red-100 border-red-500 text-red-800', 
            'icon' => 'exclamation-triangle', 
            'message' => 'OVERDUE'
        ];
    } elseif ($hoursRemaining <= 24) {
        return [
            'status' => 'critical', 
            'class' => 'bg-orange-100 border-orange-500 text-orange-800', 
            'icon' => 'exclamation-circle', 
            'message' => $hoursRemaining . 'h remaining'
        ];
    } elseif ($hoursRemaining <= 72) {
        return [
            'status' => 'warning', 
            'class' => 'bg-yellow-100 border-yellow-500 text-yellow-800', 
            'icon' => 'clock', 
            'message' => $diff->days . 'd ' . $diff->h . 'h remaining'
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

// Handle marking submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_marking') {
    try {
        $teacher_feedback = trim($_POST['teacher_feedback'] ?? '');
        $question_marks = $_POST['question_marks'] ?? [];
        
        // Get the exam questions and current attempt
        $stmt = $conn->prepare("
            SELECT 
                me.questions,
                mea.answers,
                mea.user_id,
                s.first_name,
                s.surname,
                me.course_id
            FROM mock_exam_attempts mea
            JOIN mock_exams me ON mea.exam_id = me.id
            JOIN students s ON mea.user_id = s.id
            WHERE mea.id = :attempt_id
        ");
        $stmt->execute([':attempt_id' => $attempt_id]);
        $attempt_data = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$attempt_data) {
            throw new Exception("Attempt not found");
        }
        
        // Decode questions and answers
        $questions = !empty($attempt_data['questions']) ? json_decode($attempt_data['questions'], true) : [];
        $answers = !empty($attempt_data['answers']) ? json_decode($attempt_data['answers'], true) : [];
        
        if (!is_array($questions)) $questions = [];
        if (!is_array($answers)) $answers = [];
        
        // Calculate total marks and earned marks
        $total_marks = 0;
        $earned_marks = 0;
        
        foreach ($questions as $index => $question) {
            $question_total = (int)($question['marks'] ?? 1);
            $total_marks += $question_total;
            
            $qType = strtolower($question['type'] ?? '');
            $isMCQ = ($qType === 'mcq' || $qType === 'multiple_choice');
            
            if ($isMCQ) {
                // For MCQ, auto-grade
                $student_answer = $answers[$index] ?? '';
                $correct_answer = $question['correct_answer'] ?? '';
                
                if ($student_answer == $correct_answer || $student_answer === $correct_answer) {
                    $earned_marks += $question_total;
                }
            } else {
                // For short answer, use teacher's marks
                $earned_marks += isset($question_marks[$index]) ? (float)$question_marks[$index] : 0;
            }
        }
        
        // Calculate percentage
        $final_percentage = $total_marks > 0 ? ($earned_marks / $total_marks) * 100 : 0;
        
        // Update attempt with all grading information
        $stmt = $conn->prepare("
            UPDATE mock_exam_attempts 
            SET score = :score,
                final_score = :final_score,
                teacher_marks = :teacher_marks,
                teacher_feedback = :feedback,
                graded_by = :teacher_id,
                graded_at = NOW(),
                marking_status = 'graded'
            WHERE id = :attempt_id
        ");
        
        $success = $stmt->execute([
            ':score' => $final_percentage,
            ':final_score' => $earned_marks,
            ':teacher_marks' => json_encode($question_marks),
            ':feedback' => $teacher_feedback,
            ':teacher_id' => $teacher_id,
            ':attempt_id' => $attempt_id
        ]);
        
        if (!$success) {
            throw new Exception("Failed to update marks");
        }
        
        // Create notification for student
        $notif_stmt = $conn->prepare("
            INSERT INTO notifications (user_id, type, message, is_read, created_at)
            VALUES (:user_id, 'exam', :message, 0, NOW())
        ");
        
        $message = sprintf(
            "Your mock exam '%s' has been graded. You scored %.1f%% (%d/%d marks). Click to view detailed feedback.",
            'Mock Exam', // You might want to pass exam title
            $final_percentage,
            $earned_marks,
            $total_marks
        );
        
        $notif_stmt->execute([
            ':user_id' => $attempt_data['user_id'],
            ':message' => $message
        ]);
        
        // Log the grading activity
        error_log("Teacher {$teacher_id} graded attempt {$attempt_id}: {$earned_marks}/{$total_marks} = {$final_percentage}%");
        
        $student_name = $attempt_data['first_name'] . ' ' . $attempt_data['surname'];
        $_SESSION['success_message'] = "✓ Successfully graded! {$student_name} scored {$earned_marks}/{$total_marks} marks (" . number_format($final_percentage, 1) . "%)";
        
        // Redirect to assignments page
        header("Location: assignments.php");
        exit();
        
    } catch (Exception $e) {
        error_log("Error submitting marks: " . $e->getMessage());
        $_SESSION['error_message'] = "Error submitting marks: " . $e->getMessage();
    }
}

// Fetch attempt details
try {
    $stmt = $conn->prepare("
        SELECT 
            mea.*,
            me.title as exam_title,
            me.questions as exam_questions,
            me.duration,
            me.marking_deadline,
            c.course_name,
            s.first_name,
            s.surname as last_name,
            s.id_passport as student_number,
            s.email
        FROM mock_exam_attempts mea
        JOIN mock_exams me ON mea.exam_id = me.id
        JOIN students s ON mea.user_id = s.id
        LEFT JOIN courses c ON me.course_id = c.id
        WHERE mea.id = :attempt_id
    ");
    $stmt->execute([':attempt_id' => $attempt_id]);
    $attempt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$attempt) {
        header("Location: assignments.php");
        exit();
    }
    
    // Decode questions and answers
    $questions = !empty($attempt['exam_questions']) ? json_decode($attempt['exam_questions'], true) : [];
    $student_answers = !empty($attempt['answers']) ? json_decode($attempt['answers'], true) : [];
    $teacher_marks = !empty($attempt['teacher_marks']) ? json_decode($attempt['teacher_marks'], true) : [];
    
    // Ensure arrays
    if (!is_array($questions)) $questions = [];
    if (!is_array($student_answers)) $student_answers = [];
    if (!is_array($teacher_marks)) $teacher_marks = [];
    
} catch (PDOException $e) {
    error_log("Error fetching attempt: " . $e->getMessage());
    $_SESSION['error_message'] = "Error loading submission data.";
    header("Location: assignments.php");
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mark Submission - <?php echo htmlspecialchars($attempt['exam_title']); ?></title>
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
        
        .question-card { 
            transition: all 0.3s ease; 
            border-left: 4px solid transparent;
        }
        .question-card.mcq { border-left-color: #3b82f6; }
        .question-card.short-answer { border-left-color: #f59e0b; }
        .question-card:hover { box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
        
        .correct-answer { background-color: #d1fae5; border: 2px solid #059669; }
        .incorrect-answer { background-color: #fee2e2; border: 2px solid #dc2626; }
        .student-answer { background-color: #dbeafe; border: 2px solid #3b82f6; }
        
        .marks-input {
            width: 80px;
            text-align: center;
        }
        
        .score-calculator {
            position: sticky;
            top: 20px;
            z-index: 10;
        }
    </style>
</head>
<body class="bg-beige">
    <div class="min-h-screen py-8">
        <div class="container mx-auto px-4 max-w-5xl">
            <?php if (isset($_SESSION['error_message'])): ?>
            <div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-6 rounded">
                <i class="fas fa-exclamation-circle mr-2"></i>
                <?php echo htmlspecialchars($_SESSION['error_message']); unset($_SESSION['error_message']); ?>
            </div>
            <?php endif; ?>
            
            <!-- Header -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
                <div class="flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                    <div class="flex items-center">
                        <a href="assignments.php" class="mr-4 text-navy hover:text-gold transition">
                            <i class="fas fa-arrow-left text-2xl"></i>
                        </a>
                        <div>
                            <h1 class="text-2xl font-bold text-navy">
                                <i class="fas fa-pen-fancy text-gold mr-2"></i>
                                Mark Submission
                            </h1>
                            <p class="text-gray-600 mt-1"><?php echo htmlspecialchars($attempt['exam_title']); ?></p>
                        </div>
                    </div>
                    <span class="px-4 py-2 bg-purple-100 text-purple-800 rounded-full font-semibold">
                        <i class="fas fa-graduation-cap mr-1"></i>Marking Mode
                    </span>
                </div>
            </div>
            
            <!-- Live Score Calculator (Sticky) -->
            <div class="bg-gradient-to-r from-blue-500 to-yellow-500 rounded-xl shadow-lg p-6 mb-6 text-white score-calculator">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-lg font-bold mb-1">
                            <i class="fas fa-calculator mr-2"></i>Current Score
                        </h3>
                        <p class="text-sm opacity-90">Updates as you mark</p>
                    </div>
                    <div class="text-right">
                        <div class="text-4xl font-bold" id="currentScore">0</div>
                        <div class="text-sm opacity-90">
                            out of <span id="totalMarks">0</span> marks
                        </div>
                        <div class="text-2xl font-bold mt-2">
                            <span id="percentage">0</span>%
                        </div>
                    </div>
                </div>
                <div class="mt-4 bg-white/20 rounded-full h-3 overflow-hidden">
                    <div id="progressBar" class="bg-white h-full transition-all duration-300" style="width: 0%"></div>
                </div>
            </div>
            
            <!-- Student Info Card -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
                <h2 class="text-lg font-bold text-navy mb-4">
                    <i class="fas fa-user-graduate text-gold mr-2"></i>Student Information
                </h2>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <div class="flex items-center mb-3">
                            <div class="w-12 h-12 bg-navy rounded-full flex items-center justify-center mr-3">
                                <span class="text-white font-bold">
                                    <?php echo strtoupper(substr($attempt['first_name'], 0, 1) . substr($attempt['last_name'], 0, 1)); ?>
                                </span>
                            </div>
                            <div>
                                <p class="font-semibold text-navy"><?php echo htmlspecialchars($attempt['first_name'] . ' ' . $attempt['last_name']); ?></p>
                                <p class="text-sm text-gray-600"><?php echo htmlspecialchars($attempt['email']); ?></p>
                            </div>
                        </div>
                        <p class="text-sm"><strong>Student Number:</strong> <?php echo htmlspecialchars($attempt['student_number'] ?? 'N/A'); ?></p>
                        <p class="text-sm"><strong>Course:</strong> <?php echo htmlspecialchars($attempt['course_name']); ?></p>
                    </div>
                    <div>
                        <p class="text-sm mb-2"><strong>Submitted:</strong> <?php echo date('M d, Y H:i', strtotime($attempt['completed_at'] ?? $attempt['start_time'])); ?></p>
                        <p class="text-sm mb-2"><strong>Previous Score:</strong> 
                            <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full font-semibold">
                                <?php echo number_format($attempt['score'] ?? 0, 1); ?>%
                            </span>
                        </p>
                        <p class="text-sm mb-2"><strong>Status:</strong> 
                            <span class="px-3 py-1 <?php echo ($attempt['marking_status'] ?? 'pending') === 'pending' ? 'bg-yellow-100 text-yellow-800' : 'bg-green-100 text-green-800'; ?> rounded-full text-xs font-semibold">
                                <?php echo ucfirst($attempt['marking_status'] ?? 'pending'); ?>
                            </span>
                        </p>
                    </div>
                </div>
            </div>
            
            <!-- Marking Deadline Warning -->
            <?php if (!empty($attempt['marking_deadline'])): 
                $deadline_urgency = getDeadlineUrgency($attempt['marking_deadline']);
            ?>
            <div class="bg-white rounded-xl shadow-lg p-4 mb-6 border-l-4 <?php echo $deadline_urgency['class']; ?>">
                <div class="flex items-center">
                    <i class="fas fa-<?php echo $deadline_urgency['icon']; ?> text-2xl mr-3"></i>
                    <div>
                        <h4 class="font-bold">
                            <i class="fas fa-user-clock mr-1"></i>
                            Marking Deadline: <?php echo date('M j, Y g:i A', strtotime($attempt['marking_deadline'])); ?>
                        </h4>
                        <p class="text-sm"><?php echo $deadline_urgency['message']; ?></p>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            
            <!-- Marking Form -->
            <form method="POST" action="" id="markingForm">
                <input type="hidden" name="action" value="submit_marking">
                
                <!-- Questions -->
                <div class="space-y-6 mb-6">
                    <?php 
                    $question_number = 1;
                    $total_marks = 0;
                    $question_data = [];
                    
                    foreach ($questions as $index => $question): 
                        $question_marks = (int)($question['marks'] ?? 1);
                        $total_marks += $question_marks;
                        $student_answer = $student_answers[$index] ?? '';
                        $current_mark = $teacher_marks[$index] ?? 0;
                        
                        $qType = strtolower($question['type'] ?? '');
                        $isMCQ = ($qType === 'mcq' || $qType === 'multiple_choice');
                        
                        $mcq_marks = 0;
                        if ($isMCQ) {
                            $correct_answer = $question['correct_answer'] ?? null;
                            if ($student_answer == $correct_answer || $student_answer === $correct_answer) {
                                $mcq_marks = $question_marks;
                            }
                        }
                        
                        $question_data[] = [
                            'index' => $index,
                            'marks' => $question_marks,
                            'isMCQ' => $isMCQ,
                            'mcqMarks' => $mcq_marks
                        ];
                    ?>
                    <div class="bg-white rounded-xl shadow-lg p-6 question-card <?php echo $isMCQ ? 'mcq' : 'short-answer'; ?>">
                        <div class="flex items-start justify-between mb-4">
                            <div class="flex-1">
                                <div class="flex items-center gap-2 mb-2">
                                    <span class="px-3 py-1 bg-navy text-white rounded-full text-sm font-bold">
                                        Q<?php echo $question_number; ?>
                                    </span>
                                    <span class="px-3 py-1 <?php echo $isMCQ ? 'bg-blue-100 text-blue-800' : 'bg-orange-100 text-orange-800'; ?> rounded-full text-xs font-semibold">
                                        <i class="fas fa-<?php echo $isMCQ ? 'check-circle' : 'pen'; ?> mr-1"></i>
                                        <?php echo $isMCQ ? 'Multiple Choice' : 'Short Answer'; ?>
                                    </span>
                                    <span class="px-3 py-1 bg-gray-100 text-gray-800 rounded-full text-xs font-semibold">
                                        <?php echo $question_marks; ?> <?php echo $question_marks === 1 ? 'mark' : 'marks'; ?>
                                    </span>
                                </div>
                                <p class="text-navy font-semibold"><?php echo htmlspecialchars($question['question']); ?></p>
                            </div>
                        </div>
                        
                        <?php if ($isMCQ): ?>
                            <!-- Multiple Choice Question -->
                            <div class="space-y-2 mb-4">
                                <?php 
                                $options = $question['options'] ?? [];
                                $correct_answer = $question['correct_answer'] ?? null;
                                
                                foreach ($options as $opt_index => $option): 
                                    $is_correct = ($correct_answer == $opt_index || $correct_answer === $opt_index);
                                    $is_student_answer = ($student_answer == $opt_index || $student_answer === $opt_index);
                                    $class = '';
                                    if ($is_correct) $class = 'correct-answer';
                                    elseif ($is_student_answer) $class = 'incorrect-answer';
                                ?>
                                <div class="p-3 rounded-lg border-2 <?php echo $class; ?>">
                                    <div class="flex items-center">
                                        <span class="font-bold mr-3"><?php echo chr(65 + $opt_index); ?>.</span>
                                        <span><?php echo htmlspecialchars($option); ?></span>
                                        <?php if ($is_correct): ?>
                                            <i class="fas fa-check-circle text-green-600 ml-auto"></i>
                                        <?php elseif ($is_student_answer): ?>
                                            <i class="fas fa-times-circle text-red-600 ml-auto"></i>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            
                            <div class="bg-blue-50 border-l-4 border-blue-500 p-3 rounded">
                                <p class="text-sm">
                                    <i class="fas fa-info-circle text-blue-600 mr-1"></i>
                                    <strong>Auto-graded:</strong> 
                                    <?php 
                                    $is_correct_answer = ($student_answer == $correct_answer || $student_answer === $correct_answer);
                                    echo $is_correct_answer ? 
                                        "<span class='text-green-600 font-semibold'>{$question_marks}/{$question_marks} marks</span>" : 
                                        "<span class='text-red-600 font-semibold'>0/{$question_marks} marks</span>";
                                    ?>
                                </p>
                            </div>
                            
                        <?php else: ?>
                            <!-- Short Answer Question -->
                            <div class="mb-4">
                                <label class="block text-sm font-semibold text-gray-700 mb-2">Student's Answer:</label>
                                <div class="bg-blue-50 border-2 border-blue-300 rounded-lg p-4">
                                    <?php if (!empty($student_answer)): ?>
                                        <p class="text-navy whitespace-pre-wrap"><?php echo htmlspecialchars($student_answer); ?></p>
                                    <?php else: ?>
                                        <p class="text-gray-400 italic">No answer provided</p>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <?php if (!empty($question['answer_key'])): ?>
                            <div class="mb-4">
                                <label class="block text-sm font-semibold text-gray-700 mb-2">Answer Key / Marking Guide:</label>
                                <div class="bg-green-50 border-2 border-green-300 rounded-lg p-4">
                                    <p class="text-navy whitespace-pre-wrap"><?php echo htmlspecialchars($question['answer_key']); ?></p>
                                </div>
                            </div>
                            <?php endif; ?>
                            
                            <div class="bg-orange-50 border-l-4 border-orange-500 p-4 rounded">
                                <label class="block text-sm font-semibold text-gray-700 mb-2">
                                    <i class="fas fa-star text-orange-600 mr-1"></i>
                                    Award Marks (out of <?php echo $question_marks; ?>):
                                </label>
                                <div class="flex items-center gap-4">
                                    <input 
                                        type="number" 
                                        name="question_marks[<?php echo $index; ?>]" 
                                        min="0" 
                                        max="<?php echo $question_marks; ?>" 
                                        step="0.5"
                                        value="<?php echo $current_mark; ?>"
                                        class="marks-input border-2 border-gray-300 rounded-lg px-3 py-2 font-bold text-lg focus:border-orange-500 focus:outline-none"
                                        data-question-index="<?php echo $index; ?>"
                                        onchange="updateScore()"
                                        required
                                    >
                                    <span class="text-gray-600">/ <?php echo $question_marks; ?> marks</span>
                                    <div class="flex gap-2 ml-auto">
                                        <button type="button" onclick="setMarks(<?php echo $index; ?>, 0)" class="px-3 py-1 bg-red-500 text-white rounded hover:bg-red-600 text-sm">
                                            0
                                        </button>
                                        <button type="button" onclick="setMarks(<?php echo $index; ?>, <?php echo $question_marks / 2; ?>)" class="px-3 py-1 bg-yellow-500 text-white rounded hover:bg-yellow-600 text-sm">
                                            Half
                                        </button>
                                        <button type="button" onclick="setMarks(<?php echo $index; ?>, <?php echo $question_marks; ?>)" class="px-3 py-1 bg-green-500 text-white rounded hover:bg-green-600 text-sm">
                                            Full
                                        </button>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php 
                    $question_number++;
                    endforeach; 
                    ?>
                </div>
                
                <!-- Teacher Feedback -->
                <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
                    <h3 class="text-lg font-bold text-navy mb-3">
                        <i class="fas fa-comment-dots text-gold mr-2"></i>
                        Overall Feedback for Student
                    </h3>
                    <textarea 
                        name="teacher_feedback" 
                        rows="4" 
                        class="w-full border-2 border-gray-300 rounded-lg px-4 py-3 focus:border-gold focus:outline-none resize-none"
                        placeholder="Provide constructive feedback to help the student improve..."
                    ><?php echo htmlspecialchars($attempt['teacher_feedback'] ?? ''); ?></textarea>
                    <p class="text-xs text-gray-500 mt-2">
                        <i class="fas fa-info-circle mr-1"></i>
                        This feedback will be visible to the student along with their marked exam
                    </p>
                </div>
                
                <!-- Submit Buttons -->
                <div class="bg-white rounded-xl shadow-lg p-6">
                    <div class="flex flex-col md:flex-row gap-4 justify-between items-center">
                        <div class="text-center md:text-left">
                            <p class="text-sm text-gray-600">Final Score</p>
                            <p class="text-3xl font-bold text-navy">
                                <span id="finalScore">0</span> / <?php echo $total_marks; ?>
                            </p>
                            <p class="text-xl font-semibold text-purple-600">
                                <span id="finalPercentage">0</span>%
                            </p>
                        </div>
                        <div class="flex gap-3">
                            <a href="assignments.php" class="px-6 py-3 bg-gray-500 text-white rounded-lg hover:bg-gray-600 transition font-semibold">
                                <i class="fas fa-times mr-2"></i>Cancel
                            </a>
                            <button type="submit" class="px-6 py-3 bg-green-500 text-white rounded-lg hover:bg-green-600 transition font-semibold" id="submitBtn">
                                <i class="fas fa-check mr-2"></i>Submit Marking
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
    
    <script>
        const questionData = <?php echo json_encode($question_data); ?>;
        const totalMarks = <?php echo $total_marks; ?>;
        
        document.addEventListener('DOMContentLoaded', () => {
            updateScore();
        });
        
        function setMarks(questionIndex, marks) {
            const input = document.querySelector(`input[name="question_marks[${questionIndex}]"]`);
            if (input) {
                input.value = marks;
                updateScore();
            }
        }
        
        function updateScore() {
            let currentScore = 0;
            
            questionData.forEach(q => {
                if (q.isMCQ) {
                    currentScore += q.mcqMarks;
                } else {
                    const input = document.querySelector(`input[data-question-index="${q.index}"]`);
                    if (input) {
                        currentScore += parseFloat(input.value) || 0;
                    }
                }
            });
            
            const percentage = totalMarks > 0 ? (currentScore / totalMarks * 100) : 0;
            
            document.getElementById('currentScore').textContent = currentScore.toFixed(1);
            document.getElementById('totalMarks').textContent = totalMarks;
            document.getElementById('percentage').textContent = percentage.toFixed(1);
            document.getElementById('progressBar').style.width = percentage + '%';
            
            document.getElementById('finalScore').textContent = currentScore.toFixed(1);
            document.getElementById('finalPercentage').textContent = percentage.toFixed(1);
            
            const progressBar = document.getElementById('progressBar');
            if (percentage >= 70) {
                progressBar.className = 'bg-yellow-300 h-full transition-all duration-300';
            } else if (percentage >= 50) {
                progressBar.className = 'bg-blue-300 h-full transition-all duration-300';
            } else {
                progressBar.className = 'bg-red-300 h-full transition-all duration-300';
            }
        }
        
        let formChanged = false;
        document.querySelectorAll('input, textarea').forEach(element => {
            element.addEventListener('change', () => {
                formChanged = true;
            });
        });
        
        window.addEventListener('beforeunload', (e) => {
            if (formChanged) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
        
        document.getElementById('markingForm').addEventListener('submit', (e) => {
            if (!confirm('Are you sure you want to submit these marks? This action cannot be undone.')) {
                e.preventDefault();
                return;
            }
            
            formChanged = false;
            const submitBtn = document.getElementById('submitBtn');
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>Submitting...';
            submitBtn.disabled = true;
        });
    </script>
</body>
</html>