<?php
// take_quiz.php - Student quiz taking page with lockdown features, timer, and proper grading
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'includes/config.php';
require_once 'models/Course.php';

requireRole('student');

$course = new Course();
$flash = null;

// Get content ID from URL
$content_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$content_id) {
    header('Location: student-dashboard.php');
    exit;
}

// Get user_id from session
$user_id = $_SESSION['user_id'];

// Fetch student details from database
try {
    $database = new Database();
    $pdo = $database->getConnection();
    
    $stmt = $pdo->prepare("SELECT id, first_name, surname, email FROM students WHERE id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$student) {
        error_log("take_quiz.php: Student not found for user_id: $user_id");
        session_destroy();
        header("Location: login.php");
        exit;
    }
    
    // Create display variables
    $display_name = $student['first_name'] . ' ' . $student['surname'];
    $initials = strtoupper(substr($student['first_name'], 0, 1) . substr($student['surname'], 0, 1));
    
} catch (PDOException $e) {
    error_log("take_quiz.php: Database error: " . $e->getMessage());
    session_destroy();
    header("Location: login.php");
    exit;
}

// Get the quiz content
$content = $course->getContentByIdAndType($content_id, 'quiz');

if (!$content) {
    header('Location: student-dashboard.php');
    exit;
}

// Verify student is enrolled in this course
try {
    $stmt = $pdo->prepare("
        SELECT e.id 
        FROM enrollments e 
        WHERE e.user_id = :user_id 
        AND e.course_id = :course_id
    ");
    $stmt->execute([
        'user_id' => $user_id,
        'course_id' => $content['course_id']
    ]);
    
    $enrollment = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$enrollment) {
        error_log("take_quiz.php: Student $user_id not enrolled in course " . $content['course_id']);
        $_SESSION['error'] = "You are not enrolled in this course.";
        header('Location: my-courses.php');
        exit;
    }
} catch (PDOException $e) {
    error_log("take_quiz.php: Error checking enrollment: " . $e->getMessage());
    header('Location: my-courses.php');
    exit;
}

$course_name = $content['course_name'] ?? '';

// Check date-based availability
$current_datetime = new DateTime('now', new DateTimeZone('Africa/Johannesburg'));
$open_date = !empty($content['open_date']) ? new DateTime($content['open_date'], new DateTimeZone('Africa/Johannesburg')) : null;
$close_date = !empty($content['close_date']) ? new DateTime($content['close_date'], new DateTimeZone('Africa/Johannesburg')) : null;

// Check if quiz is not yet open
if ($open_date && $current_datetime < $open_date) {
    $_SESSION['error'] = "This quiz is not yet available. Opens on " . $open_date->format('M j, Y g:i A');
    header("Location: course-content.php?course=" . urlencode($course_name));
    exit;
}

// Check if quiz has closed
if ($close_date && $current_datetime > $close_date) {
    $_SESSION['error'] = "This quiz has closed. Deadline was " . $close_date->format('M j, Y g:i A');
    header("Location: course-content.php?course=" . urlencode($course_name));
    exit;
}

// Check for latest attempt and marking status
$stmt = $pdo->prepare("
    SELECT * FROM lockdown_quiz_attempts 
    WHERE user_id = :user_id AND content_id = :content_id
    ORDER BY id DESC LIMIT 1
");
$stmt->execute([
    'user_id' => $user_id,
    'content_id' => $content_id
]);
$latest_attempt = $stmt->fetch(PDO::FETCH_ASSOC);

// Determine quiz status
$quiz_locked = false;
$awaiting_marking = false;
$can_view_results = false;
$submitted = false;

if ($latest_attempt) {
    if ($latest_attempt['submitted_at']) {
        $submitted = true;
        
        // Check if awaiting marking
        if ($latest_attempt['grading_status'] === 'pending') {
            $quiz_locked = true;
            $awaiting_marking = true;
        } else {
            // Quiz is graded (auto_graded or graded), can view results
            $can_view_results = true;
            $quiz_locked = true;
        }
    } else {
        // Active attempt in progress
        $attempt_id = $latest_attempt['id'];
        $start_time = $latest_attempt['created_at'];
    }
}

// Parse quiz content
$questions = [];
$quiz_duration = 0;
if (!empty($content['quiz_content'])) {
    $quiz_data = json_decode($content['quiz_content'], true);
    if ($quiz_data && is_array($quiz_data)) {
        $questions = $quiz_data;
    }
}

// Get duration from quiz_settings
if (!empty($content['quiz_settings'])) {
    $settings = json_decode($content['quiz_settings'], true);
    $quiz_duration = $settings['duration'] ?? 0;
}

if (empty($questions) || !is_array($questions)) {
    error_log("take_quiz.php: No questions found in quiz");
    $_SESSION['error'] = "This quiz has no questions yet.";
    if (!empty($course_name)) {
        header("Location: course-content.php?course=" . urlencode($course_name));
    } else {
        header("Location: my-courses.php");
    }
    exit;
}

// If not submitted and not locked, start new attempt or continue existing
if (!$submitted && !$quiz_locked) {
    if (!isset($attempt_id)) {
        // Start new attempt
        $start_time = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("
            INSERT INTO lockdown_quiz_attempts 
            (user_id, content_id, course_id, total_questions, created_at, grading_status) 
            VALUES (:user_id, :content_id, :course_id, :total_questions, :created_at, 'pending')
        ");
        $stmt->execute([
            'user_id' => $user_id,
            'content_id' => $content_id,
            'course_id' => $content['course_id'],
            'total_questions' => count($questions),
            'created_at' => $start_time
        ]);
        $attempt_id = $pdo->lastInsertId();
    }
}

// Calculate time remaining
if (isset($start_time) && !$submitted && !$quiz_locked && $quiz_duration > 0) {
    $duration = $quiz_duration * 60; // Convert minutes to seconds
    $elapsed = time() - strtotime($start_time);
    $time_remaining = max(0, $duration - $elapsed);
} else {
    $time_remaining = 0;
}

// Handle quiz submission
$score = 0;
$percentage = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_quiz' && !$quiz_locked) {
    $attempt_id = isset($_POST['attempt_id']) ? (int)$_POST['attempt_id'] : 0;
    $answers = $_POST['answers'] ?? [];
    $violations = isset($_POST['violations']) ? (int)$_POST['violations'] : 0;
    $time_spent = isset($_POST['time_spent']) ? (int)$_POST['time_spent'] : 0;
    
    // Detect if exam has short answer questions
    $has_short_answer = false;
    $auto_gradable_count = 0;
    $auto_score = 0;
    
    foreach ($questions as $index => $question) {
        if (!is_array($question)) continue;
        
        $question_type = $question['type'] ?? 'multiple_choice';
        
        if ($question_type === 'short_answer') {
            $has_short_answer = true;
        } else {
            $auto_gradable_count++;
        }
    }
    
    // Auto-grade MCQ and True/False
    foreach ($questions as $index => $question) {
        if (!is_array($question)) continue;
        
        $student_answer = $answers[$index] ?? '';
        $correct_answer = $question['correct_answer'] ?? '';
        $question_type = $question['type'] ?? 'multiple_choice';
        
        if ($question_type === 'multiple_choice') {
            if (strtolower(trim($student_answer)) === strtolower(trim($correct_answer))) {
                $auto_score++;
            }
        } elseif ($question_type === 'true_false') {
            if (strtolower(trim($student_answer)) === strtolower(trim($correct_answer))) {
                $auto_score++;
            }
        }
    }
    
    $submitted_at = date('Y-m-d H:i:s');
    
    // Encode student answers as JSON
    $student_answers_json = json_encode($answers, JSON_UNESCAPED_UNICODE);
    if ($student_answers_json === false) {
        $student_answers_json = '[]';
    }
    
    try {
        if ($has_short_answer) {
            // Has short answer - require manual marking
            $percentage = $auto_gradable_count > 0 ? ($auto_score / $auto_gradable_count) * 100 : 0;
            
            $stmt = $pdo->prepare("
                UPDATE lockdown_quiz_attempts 
                SET student_answers = :student_answers,
                    score = :score,
                    percentage = :percentage,
                    violations = :violations,
                    time_spent = :time_spent,
                    submitted_at = :submitted_at,
                    grading_status = 'pending',
                    is_locked = 1
                WHERE id = :attempt_id AND user_id = :user_id
            ");
            
            $stmt->execute([
                'student_answers' => $student_answers_json,
                'score' => $auto_score,
                'percentage' => $percentage,
                'violations' => $violations,
                'time_spent' => $time_spent,
                'submitted_at' => $submitted_at,
                'attempt_id' => $attempt_id,
                'user_id' => $user_id
            ]);
            
            $quiz_locked = true;
            $awaiting_marking = true;
            
            error_log("take_quiz.php: Quiz requires manual marking - Attempt ID: $attempt_id, Auto-score: $auto_score/$auto_gradable_count");
            
        } else {
            // All auto-gradable (MCQ/True-False only)
            $total_questions = count($questions);
            $percentage = $total_questions > 0 ? ($auto_score / $total_questions) * 100 : 0;
            
            $stmt = $pdo->prepare("
                UPDATE lockdown_quiz_attempts 
                SET student_answers = :student_answers,
                    score = :score,
                    percentage = :percentage,
                    violations = :violations,
                    time_spent = :time_spent,
                    submitted_at = :submitted_at,
                    grading_status = 'auto_graded',
                    is_locked = 1
                WHERE id = :attempt_id AND user_id = :user_id
            ");
            
            $stmt->execute([
                'student_answers' => $student_answers_json,
                'score' => $auto_score,
                'percentage' => $percentage,
                'violations' => $violations,
                'time_spent' => $time_spent,
                'submitted_at' => $submitted_at,
                'attempt_id' => $attempt_id,
                'user_id' => $user_id
            ]);
            
            $can_view_results = true;
            $quiz_locked = true;
            $score = $percentage;
            
            error_log("take_quiz.php: Quiz auto-graded - Attempt ID: $attempt_id, Score: $auto_score/$total_questions ($percentage%)");
        }
        
        $submitted = true;
        
        // Refresh attempt data
        $stmt = $pdo->prepare("SELECT * FROM lockdown_quiz_attempts WHERE id = :attempt_id");
        $stmt->execute(['attempt_id' => $attempt_id]);
        $latest_attempt = $stmt->fetch(PDO::FETCH_ASSOC);
        
    } catch (PDOException $e) {
        error_log("take_quiz.php: Error saving quiz: " . $e->getMessage());
        $_SESSION['error'] = "Error saving your quiz results. Please contact support.";
    }
}

// Check if there are any short answer questions
$has_short_answer_questions = false;
foreach ($questions as $q) {
    if (isset($q['type']) && $q['type'] === 'short_answer') {
        $has_short_answer_questions = true;
        break;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($content['title']); ?> - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --navy: #1e3a6c;
            --gold: #fbbf24;
            --beige: #f5f5dc;
            --purple: #7c3aed;
        }
        body { 
            font-family: 'Poppins', sans-serif;
            user-select: none;
        }
        .bg-navy { background-color: var(--navy); }
        .bg-purple { background-color: var(--purple); }
        .bg-beige { background-color: var(--beige); }
        .text-navy { color: var(--navy); }
        .question-card { transition: all 0.3s ease; }
        .correct-answer { border: 2px solid #10b981; background-color: #d1fae5; }
        .incorrect-answer { border: 2px solid #ef4444; background-color: #fee2e2; }
        
        .lockdown-warning {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.95);
            z-index: 9999;
            display: none;
            align-items: center;
            justify-content: center;
        }
        .lockdown-warning.active { display: flex; }
        
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.5; }
        }
        
        .pulse-animation {
            animation: pulse 2s infinite;
        }
        
        .timer-warning {
            animation: blink 1s ease-in-out infinite;
        }
        
        @keyframes blink {
            0%, 100% { background-color: #fef3c7; }
            50% { background-color: #fef3c7; }
        }
    </style>
</head>
<body class="bg-beige">
    
    <!-- Lockdown Warning Modal -->
    <div id="lockdownWarning" class="lockdown-warning">
        <div class="bg-white rounded-xl p-8 max-w-md text-center">
            <div class="w-20 h-20 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-4">
                <i class="fas fa-exclamation-triangle text-red-600 text-3xl"></i>
            </div>
            <h2 class="text-2xl font-bold text-navy mb-3">Security Alert</h2>
            <p class="text-gray-700 mb-4" id="warningMessage">You attempted to leave the quiz. This action has been logged.</p>
            <p class="text-sm text-gray-600 mb-6">Warning <span id="violationCount">1</span> of 3. After 3 violations, your quiz will be auto-submitted.</p>
            <button onclick="dismissWarning()" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition">
                Return to Quiz
            </button>
        </div>
    </div>

    <header class="bg-white shadow-md">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center space-x-4">
                    <?php if ($submitted || $quiz_locked): ?>
                    <a href="course-content.php?course=<?php echo urlencode($course_name); ?>" class="text-gray-600 hover:text-navy">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Course
                    </a>
                    <div class="border-l border-gray-300 h-6"></div>
                    <?php endif; ?>
                    <div>
                        <h1 class="text-xl font-bold text-navy"><?php echo htmlspecialchars($content['title']); ?></h1>
                        <p class="text-sm text-gray-600"><?php echo htmlspecialchars($content['course_name']); ?></p>
                    </div>
                </div>
                <div class="flex items-center space-x-4">
                    <?php if (!$submitted && !$quiz_locked): ?>
                    <div id="timerContainer" class="<?php echo $quiz_duration > 0 ? '' : 'hidden'; ?>">
                        <div class="flex items-center space-x-2 bg-blue-50 px-4 py-2 rounded-lg">
                            <i class="fas fa-clock text-blue-600"></i>
                            <span id="timer" class="text-sm text-blue-600 font-bold">--:--</span>
                        </div>
                    </div>
                    <div class="flex items-center space-x-2 bg-red-50 px-3 py-1 rounded-lg">
                        <i class="fas fa-shield-alt text-red-600"></i>
                        <span class="text-sm text-red-600 font-medium">Lockdown Active</span>
                    </div>
                    <?php endif; ?>
                    <div class="w-8 h-8 bg-purple rounded-full flex items-center justify-center">
                        <span class="text-white font-bold text-sm"><?php echo htmlspecialchars($initials); ?></span>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <main class="container mx-auto px-6 py-8 max-w-4xl">
        
        <?php if ($awaiting_marking): ?>
        
        <!-- Awaiting Marking Message -->
        <div class="bg-white rounded-xl shadow-2xl p-8 mb-6">
            <div class="text-center">
                <div class="w-24 h-24 bg-yellow-100 rounded-full flex items-center justify-center mx-auto mb-6 pulse-animation">
                    <i class="fas fa-hourglass-half text-yellow-600 text-4xl"></i>
                </div>
                <h2 class="text-3xl font-bold text-navy mb-3">Quiz Submitted Successfully!</h2>
                <p class="text-xl text-gray-700 mb-6">
                    Your quiz is currently being reviewed by your teacher.
                </p>
                
                <div class="bg-yellow-50 border-l-4 border-yellow-600 rounded-lg p-6 mb-6 text-left max-w-md mx-auto">
                    <div class="flex items-start">
                        <i class="fas fa-info-circle text-yellow-600 text-xl mr-3 mt-1"></i>
                        <div>
                            <h3 class="text-lg font-bold text-yellow-800 mb-2">What Happens Next?</h3>
                            <ul class="text-sm text-yellow-700 space-y-2">
                                <li><i class="fas fa-check-circle mr-2"></i>Your teacher will review and mark your quiz</li>
                                <li><i class="fas fa-bell mr-2"></i>You'll receive a notification when marking is complete</li>
                                <li><i class="fas fa-eye mr-2"></i>You can then view your detailed results and feedback</li>
                                <li><i class="fas fa-lock mr-2"></i>Quiz is locked until marking is complete</li>
                            </ul>
                        </div>
                    </div>
                </div>
                
                <p class="text-sm text-gray-600 mb-6">
                    <i class="fas fa-clock mr-2"></i>
                    Submitted: <?php echo date('F j, Y \a\t g:i A', strtotime($latest_attempt['submitted_at'])); ?>
                </p>
                
                <div class="flex gap-4 justify-center">
                    <a href="student-dashboard.php" class="bg-purple text-white px-8 py-3 rounded-lg hover:bg-indigo-700 transition text-lg font-semibold">
                        <i class="fas fa-home mr-2"></i>Go to Dashboard
                    </a>
                    <a href="course-content.php?course=<?php echo urlencode($course_name); ?>" class="bg-navy text-white px-8 py-3 rounded-lg hover:bg-opacity-90 transition text-lg font-semibold">
                        <i class="fas fa-book mr-2"></i>Back to Course
                    </a>
                </div>
            </div>
        </div>
        
        <?php elseif ($submitted && $can_view_results): ?>
        
        <!-- Quiz Results -->
        <div class="bg-white rounded-xl shadow-lg p-8 text-center">
            <div class="w-24 h-24 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-6">
                <i class="fas fa-check-circle text-green-600 text-4xl"></i>
            </div>
            <h2 class="text-3xl font-bold text-navy mb-4">Quiz Successfully Completed!</h2>
            
            <div class="bg-gray-50 rounded-lg p-6 mb-6 max-w-2xl mx-auto">
                <div class="text-center">
                    <div class="text-5xl font-bold text-purple mb-2">
                        <?php echo isset($latest_attempt['final_score']) ? number_format($latest_attempt['final_score'], 1) : number_format($latest_attempt['percentage'], 1); ?>%
                    </div>
                    <div class="text-lg text-gray-600 mb-4">Final Score</div>
                    <div class="text-sm text-gray-500">
                        Score: <?php echo $latest_attempt['score']; ?> / <?php echo $latest_attempt['total_questions']; ?> questions
                    </div>
                </div>
            </div>

            <!-- Information Box -->
            <div class="bg-green-50 border border-green-200 rounded-lg p-4 mb-6 max-w-2xl mx-auto">
                <div class="flex items-start">
                    <i class="fas fa-check-circle text-green-600 text-xl mr-3 mt-1"></i>
                    <div>
                        <h4 class="font-semibold text-green-800 mb-2">Submission Complete</h4>
                        <ul class="text-sm text-green-700 space-y-1 text-left">
                            <li><i class="fas fa-check mr-2"></i>Quiz submitted on <?php echo date('M j, Y \a\t g:i A', strtotime($latest_attempt['submitted_at'])); ?></li>
                            <?php if ($latest_attempt['marking_status'] === 'graded' && $latest_attempt['graded_at']): ?>
                            <li><i class="fas fa-check mr-2"></i>Graded on <?php echo date('M j, Y \a\t g:i A', strtotime($latest_attempt['graded_at'])); ?></li>
                            <?php endif; ?>
                            <li><i class="fas fa-check mr-2"></i>All answers have been recorded</li>
                            <li><i class="fas fa-lock mr-2"></i>Quiz is now locked</li>
                        </ul>
                    </div>
                </div>
            </div>
            
            <!-- Action Buttons -->
            <div class="mt-8 flex justify-center gap-4">
                <a href="course-content.php?course=<?php echo urlencode($course_name); ?>" class="bg-gray-200 text-gray-700 px-6 py-3 rounded-lg hover:bg-gray-300 transition">
                    <i class="fas fa-arrow-left mr-2"></i>Back to Course
                </a>
                <a href="student-dashboard.php" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition">
                    <i class="fas fa-home mr-2"></i>Dashboard
                </a>
            </div>
        </div>
        
        <?php else: ?>
        
        <!-- Lockdown Notice -->
        <div class="bg-red-50 border-l-4 border-red-600 rounded-lg p-6 mb-6">
            <div class="flex items-start">
                <i class="fas fa-lock text-red-600 text-xl mr-3 mt-1"></i>
                <div>
                    <h3 class="text-lg font-bold text-red-800 mb-2">Quiz Lockdown Mode Active</h3>
                    <ul class="text-sm text-red-700 space-y-1">
                        <li><i class="fas fa-ban mr-2"></i>Do not switch tabs or minimize the browser</li>
                        <li><i class="fas fa-ban mr-2"></i>Do not open new windows or tabs</li>
                        <li><i class="fas fa-ban mr-2"></i>Do not use the back button</li>
                        <li><i class="fas fa-exclamation-circle mr-2"></i>3 violations will auto-submit your quiz</li>
                        <li><i class="fas fa-info-circle mr-2"></i>All activity is being monitored and logged</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Single Attempt Notice -->
        <div class="bg-blue-50 border-l-4 border-blue-600 rounded-lg p-6 mb-6">
            <div class="flex items-start">
                <i class="fas fa-info-circle text-blue-600 text-xl mr-3 mt-1"></i>
                <div class="flex-1">
                    <h3 class="text-lg font-bold text-blue-800 mb-2">Single Attempt Only</h3>
                    <p class="text-sm text-blue-700 mb-2">
                        This quiz can only be taken once. Make sure you are ready before starting.
                    </p>
                    <div class="flex items-center justify-between bg-blue-100 rounded-lg p-3">
                        <div class="flex items-center">
                            <i class="fas fa-exclamation-triangle text-blue-600 mr-2"></i>
                            <span class="text-sm font-semibold text-blue-800">
                                Once submitted, the quiz cannot be retaken
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Quiz Instructions -->
        <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
            <div class="flex items-start">
                <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center mr-4 flex-shrink-0">
                    <i class="fas fa-info-circle text-blue-600 text-xl"></i>
                </div>
                <div>
                    <h2 class="text-lg font-bold text-navy mb-2">Quiz Instructions</h2>
                    <?php if (!empty($content['description'])): ?>
                    <p class="text-gray-700 mb-3"><?php echo nl2br(htmlspecialchars($content['description'])); ?></p>
                    <?php endif; ?>
                    <ul class="text-sm text-gray-600 space-y-1">
                        <li><i class="fas fa-check text-green-600 mr-2"></i>Total Questions: <?php echo count($questions); ?></li>
                        <?php if ($quiz_duration > 0): ?>
                        <li><i class="fas fa-clock text-green-600 mr-2"></i>Time Limit: <?php echo $quiz_duration; ?> minutes</li>
                        <?php endif; ?>
                        <li><i class="fas fa-check text-green-600 mr-2"></i>Answer all questions before submitting</li>
                        <li><i class="fas fa-check text-green-600 mr-2"></i>Multiple choice and true/false are auto-graded</li>
                        <?php if ($has_short_answer_questions): ?>
                        <li><i class="fas fa-info-circle text-blue-600 mr-2"></i>Short answer questions require teacher grading - results will be available after review</li>
                        <?php endif; ?>
                        <li><i class="fas fa-exclamation-triangle text-red-600 mr-2"></i>Single attempt only - no retakes allowed</li>
                        <?php if ($quiz_duration > 0): ?>
                        <li><i class="fas fa-exclamation-triangle text-red-600 mr-2"></i>Quiz will auto-submit when time expires</li>
                        <?php endif; ?>
                    </ul>
                    <button onclick="startQuiz()" class="mt-4 bg-purple text-white px-6 py-2 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-play mr-2"></i>Start Quiz (Enter Fullscreen)
                    </button>
                </div>
            </div>
        </div>

        <!-- Quiz Form -->
        <form method="POST" id="quizForm" style="display: none;">
            <input type="hidden" name="action" value="submit_quiz">
            <input type="hidden" name="attempt_id" value="<?php echo isset($attempt_id) ? $attempt_id : ''; ?>">
            <input type="hidden" name="violations" id="violationsInput" value="0">
            <input type="hidden" name="time_spent" id="timeSpentInput" value="0">
            
            <div class="space-y-6">
                <?php foreach ($questions as $index => $question): ?>
                <?php if (is_array($question)): ?>
                <div class="bg-white rounded-xl shadow-lg p-6 question-card">
                    <div class="flex items-start mb-4">
                        <div class="w-8 h-8 bg-purple text-white rounded-full flex items-center justify-center mr-3 flex-shrink-0 font-bold">
                            <?php echo $index + 1; ?>
                        </div>
                        <div class="flex-1">
                            <h3 class="font-semibold text-navy text-lg"><?php echo nl2br(htmlspecialchars($question['question'])); ?></h3>
                            <?php if (isset($question['type']) && $question['type'] === 'short_answer'): ?>
                            <span class="inline-block bg-yellow-100 text-yellow-800 text-xs px-2 py-1 rounded mt-2">
                                <i class="fas fa-pencil-alt mr-1"></i>Manual Grading Required
                            </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="ml-11">
                        <?php if ($question['type'] === 'multiple_choice'): ?>
                        <div class="space-y-2">
                            <?php foreach ($question['options'] as $opt_index => $option): ?>
                            <?php if (!empty(trim($option))): ?>
                            <label class="flex items-center p-3 border border-gray-300 rounded-lg hover:bg-gray-50 cursor-pointer transition">
                                <input type="radio" name="answers[<?php echo $index; ?>]" value="<?php echo htmlspecialchars($option); ?>" class="mr-3" required>
                                <span><?php echo htmlspecialchars($option); ?></span>
                            </label>
                            <?php endif; ?>
                            <?php endforeach; ?>
                        </div>

                        <?php elseif ($question['type'] === 'true_false'): ?>
                        <div class="space-y-2">
                            <label class="flex items-center p-3 border border-gray-300 rounded-lg hover:bg-gray-50 cursor-pointer transition">
                                <input type="radio" name="answers[<?php echo $index; ?>]" value="True" class="mr-3" required>
                                <span>True</span>
                            </label>
                            <label class="flex items-center p-3 border border-gray-300 rounded-lg hover:bg-gray-50 cursor-pointer transition">
                                <input type="radio" name="answers[<?php echo $index; ?>]" value="False" class="mr-3" required>
                                <span>False</span>
                            </label>
                        </div>

                        <?php else: ?>
                        <textarea name="answers[<?php echo $index; ?>]" rows="4" class="w-full p-3 border border-gray-300 rounded-lg" placeholder="Type your answer here..." required></textarea>
                        <p class="text-xs text-gray-500 mt-2">
                            <i class="fas fa-info-circle mr-1"></i>This question will be marked by your teacher
                        </p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                <?php endforeach; ?>
            </div>

            <div class="mt-8 flex justify-end">
                <button type="submit" class="bg-purple text-white px-8 py-3 rounded-lg hover:bg-indigo-700 transition text-lg font-semibold">
                    <i class="fas fa-check-circle mr-2"></i>Submit Quiz
                </button>
            </div>
        </form>

        <?php endif; ?>
    </main>

    <?php if (!$submitted && !$quiz_locked): ?>
    <script>
        let violations = 0;
        const MAX_VIOLATIONS = 3;
        let quizStarted = false;
        let warningActive = false;
        let timeSpent = 0;
        let timeLimit = <?php echo $quiz_duration * 60; ?>; // Convert to seconds
        let timeRemaining = <?php echo $time_remaining; ?>;
        let timerInterval;
        let timeSpentInterval;

        // Update time spent every second
        timeSpentInterval = setInterval(() => {
            if (quizStarted && !document.getElementById('quizForm').submitted) {
                timeSpent++;
                document.getElementById('timeSpentInput').value = timeSpent;
            }
        }, 1000);

        // Timer function
        function startTimer() {
            if (timeLimit <= 0) {
                document.getElementById('timerContainer').classList.add('hidden');
                return;
            }

            document.getElementById('timerContainer').classList.remove('hidden');
            updateTimerDisplay();

            timerInterval = setInterval(() => {
                if (!quizStarted || document.getElementById('quizForm').submitted) {
                    clearInterval(timerInterval);
                    return;
                }

                timeRemaining--;
                updateTimerDisplay();

                if (timeRemaining <= 0) {
                    clearInterval(timerInterval);
                    alert('Time is up! Your quiz is being submitted automatically.');
                    document.getElementById('quizForm').submit();
                } else if (timeRemaining <= 300) { // 5 minutes warning
                    document.getElementById('timerContainer').classList.add('timer-warning');
                }
            }, 1000);
        }

        function updateTimerDisplay() {
            if (timeLimit <= 0) return;

            const minutes = Math.floor(timeRemaining / 60);
            const seconds = timeRemaining % 60;
            const timerElement = document.getElementById('timer');
            
            timerElement.textContent = `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
            
            if (timeRemaining <= 300) { // 5 minutes or less
                timerElement.classList.remove('text-blue-600');
                timerElement.classList.add('text-red-600');
                const container = document.getElementById('timerContainer');
                container.classList.remove('bg-blue-50');
                container.classList.add('bg-red-50');
            }
        }

        document.addEventListener('contextmenu', e => e.preventDefault());

        document.addEventListener('keydown', function(e) {
            if (!quizStarted) return;
            
            if ((e.ctrlKey || e.metaKey) && (
                e.key === 't' || e.key === 'n' || e.key === 'w' || 
                e.key === 'r' || e.key === 'p' || e.key === 's' || 
                e.key === 'c' || e.key === 'v' || e.key === 'x' || e.key === 'u'
            )) {
                e.preventDefault();
                logViolation('Attempted to use keyboard shortcut: ' + e.key);
            }
            
            if (e.key.startsWith('F') && e.key !== 'F11') {
                e.preventDefault();
            }
        });

        function startQuiz() {
            const elem = document.documentElement;
            if (elem.requestFullscreen) {
                elem.requestFullscreen().then(() => {
                    quizStarted = true;
                    document.getElementById('quizForm').style.display = 'block';
                    document.querySelector('.bg-red-50').style.display = 'none';
                    const instructionCard = document.querySelector('.bg-white');
                    if (instructionCard) instructionCard.style.display = 'none';
                    const singleAttemptCard = document.querySelector('.bg-blue-50');
                    if (singleAttemptCard) singleAttemptCard.style.display = 'none';
                    
                    // Start the timer
                    startTimer();
                }).catch(err => {
                    alert('Please allow fullscreen mode to start the quiz.');
                });
            }
        }

        document.addEventListener('fullscreenchange', function() {
            if (!document.fullscreenElement && quizStarted && !document.getElementById('quizForm').submitted) {
                logViolation('Exited fullscreen mode');
            }
        });

        document.addEventListener('visibilitychange', function() {
            if (document.hidden && quizStarted && !warningActive) {
                logViolation('Switched away from quiz tab');
            }
        });

        window.addEventListener('blur', function() {
            if (quizStarted && !warningActive) {
                logViolation('Switched to another window/application');
            }
        });

        history.pushState(null, null, location.href);
        window.onpopstate = function() {
            if (quizStarted) {
                history.go(1);
                logViolation('Attempted to use back button');
            }
        };

        function logViolation(message) {
            violations++;
            console.log('Security Violation #' + violations + ': ' + message);
            
            document.getElementById('violationsInput').value = violations;
            
            warningActive = true;
            document.getElementById('lockdownWarning').classList.add('active');
            document.getElementById('warningMessage').textContent = message;
            document.getElementById('violationCount').textContent = violations;
            
            if (violations >= MAX_VIOLATIONS) {
                setTimeout(() => {
                    alert('Maximum violations reached. Your quiz is being submitted automatically.');
                    document.getElementById('quizForm').submit();
                }, 2000);
            }
        }

        function dismissWarning() {
            warningActive = false;
            document.getElementById('lockdownWarning').classList.remove('active');
            
            if (!document.fullscreenElement && quizStarted) {
                const elem = document.documentElement;
                if (elem.requestFullscreen) {
                    elem.requestFullscreen();
                }
            }
        }

        document.getElementById('quizForm').addEventListener('submit', function() {
            this.submitted = true;
            quizStarted = false;
            if (timerInterval) {
                clearInterval(timerInterval);
            }
            if (timeSpentInterval) {
                clearInterval(timeSpentInterval);
            }
        });

        document.querySelectorAll('textarea').forEach(textarea => {
            textarea.addEventListener('copy', e => e.preventDefault());
            textarea.addEventListener('paste', e => e.preventDefault());
            textarea.addEventListener('cut', e => e.preventDefault());
        });
    </script>
    <?php endif; ?>
</body>
</html>