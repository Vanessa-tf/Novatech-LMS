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

$user_id = $_SESSION['user_id'];

// Fetch enrolled course IDs
try {
    $stmt = $pdo->prepare("SELECT course_id FROM enrollments WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $enrolled_course_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    error_log("Error fetching enrolled courses for user $user_id: " . $e->getMessage());
    header("Location: student-dashboard.php");
    exit;
}

// Check if there are enrolled courses
if (empty($enrolled_course_ids)) {
    error_log("No enrolled courses for user $user_id");
    header("Location: student-dashboard.php");
    exit;
}

// Fetch student details for display
try {
    $stmt = $pdo->prepare("SELECT first_name, surname FROM students WHERE id = ?");
    $stmt->execute([$user_id]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$student) {
        session_destroy();
        header("Location: login.php");
        exit;
    }
    
    $display_name = $student['first_name'] . ' ' . $student['surname'];
    $initials = strtoupper(substr($student['first_name'], 0, 1) . substr($student['surname'], 0, 1));
} catch (PDOException $e) {
    error_log("Error fetching student details: " . $e->getMessage());
    $display_name = "Student";
    $initials = "ST";
}

// Fetch exam details and validate course_id
$exam_id = isset($_GET['exam_id']) ? intval($_GET['exam_id']) : 0;
$placeholders = implode(',', array_fill(0, count($enrolled_course_ids), '?'));
$stmt = $pdo->prepare("
    SELECT me.*, c.course_name 
    FROM mock_exams me 
    JOIN courses c ON me.course_id = c.id 
    WHERE me.id = ? AND me.is_active = 1 AND me.course_id IN ($placeholders)
");
$params = array_merge([$exam_id], $enrolled_course_ids);
$stmt->execute($params);
$current_exam = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$current_exam) {
    error_log("Invalid or unauthorized exam_id $exam_id for user $user_id");
    $_SESSION['error'] = "Exam not found or you are not enrolled in this course.";
    header("Location: student-dashboard.php");
    exit;
}

// Check date-based availability
$current_datetime = new DateTime('now', new DateTimeZone('Africa/Johannesburg'));
$open_date = !empty($current_exam['open_date']) ? new DateTime($current_exam['open_date'], new DateTimeZone('Africa/Johannesburg')) : null;
$close_date = !empty($current_exam['close_date']) ? new DateTime($current_exam['close_date'], new DateTimeZone('Africa/Johannesburg')) : null;

// Check if exam is not yet open
if ($open_date && $current_datetime < $open_date) {
    $_SESSION['error'] = "This exam is not yet available. Opens on " . $open_date->format('M j, Y g:i A');
    header("Location: course-content.php?course=" . urlencode($current_exam['course_name']) . "&tab=mock-exams");
    exit;
}

// Check if exam has closed
if ($close_date && $current_datetime > $close_date) {
    $_SESSION['error'] = "This exam has closed. Deadline was " . $close_date->format('M j, Y g:i A');
    header("Location: course-content.php?course=" . urlencode($current_exam['course_name']) . "&tab=mock-exams");
    exit;
}

// Check for latest attempt and marking status
$stmt = $pdo->prepare("
    SELECT * FROM mock_exam_attempts 
    WHERE user_id = ? AND exam_id = ? 
    ORDER BY id DESC LIMIT 1
");
$stmt->execute([$user_id, $exam_id]);
$latest_attempt = $stmt->fetch(PDO::FETCH_ASSOC);

// Determine exam status
$exam_locked = false;
$awaiting_marking = false;
$can_view_results = false;
$submitted = false;

if ($latest_attempt) {
    if ($latest_attempt['completed_at']) {
        $submitted = true;
        
        // Check if awaiting marking
        if ($latest_attempt['marking_status'] === 'pending') {
            $exam_locked = true;
            $awaiting_marking = true;
        } else {
            // Exam is graded (auto_graded or graded), can view results
            $can_view_results = true;
            $exam_locked = true; // Keep locked after grading
        }
    } else {
        // Active attempt in progress
        $attempt_id = $latest_attempt['id'];
        $start_time = $latest_attempt['start_time'];
    }
}

// If not submitted and not locked, allow exam
if (!$submitted && !$exam_locked) {
    // Start new attempt if no active one
    if (!isset($attempt_id)) {
        $start_time = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO mock_exam_attempts (exam_id, user_id, start_time, marking_status) VALUES (?, ?, ?, 'pending')");
        $stmt->execute([$exam_id, $user_id, $start_time]);
        $attempt_id = $pdo->lastInsertId();
    }
}

$questions = json_decode($current_exam['questions'], true);
$total_questions = count($questions);

// Only calculate time if there's an active attempt
if (isset($start_time) && !$submitted && !$exam_locked) {
    $duration = $current_exam['duration'] * 60; // Convert minutes to seconds
    $elapsed = strtotime('now') - strtotime($start_time);
    $time_remaining = max(0, $duration - $elapsed);
} else {
    $time_remaining = 0;
}

$score = 0;
$percentage = 0;
$completed_at = null;

// Handle exam submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['attempt_id']) && !$exam_locked) {
    $attempt_id = intval($_POST['attempt_id']);
    $answers = $_POST['answers'] ?? [];
    $violations = isset($_POST['violations']) ? intval($_POST['violations']) : 0;

    // Decode questions to check types
    $has_short_answer = false;
    $auto_gradable_count = 0;
    $auto_score = 0;
    
    foreach ($questions as $index => $q) {
        if ($q['type'] === 'short_answer') {
            $has_short_answer = true;
        } else {
            $auto_gradable_count++;
        }
    }
    
    // Auto-grade MCQ and True/False
    foreach ($questions as $index => $q) {
        if ($q['type'] === 'multiple_choice' && isset($answers[$index]) && $answers[$index] == $q['correct_answer']) {
            $auto_score++;
        } elseif ($q['type'] === 'true_false' && isset($answers[$index])) {
            $student_answer = strtolower($answers[$index]);
            $correct_answer = strtolower($q['correct_answer']);
            if ($student_answer === $correct_answer) {
                $auto_score++;
            }
        }
    }
    
    $completed_at = date('Y-m-d H:i:s');
    
    if ($has_short_answer || $current_exam['marking_type'] === 'teacher') {
        // Has short answer OR teacher-marked - require manual marking
        $percentage = $auto_gradable_count > 0 ? ($auto_score / $auto_gradable_count) * 100 : 0;
        
        $stmt = $pdo->prepare("
            UPDATE mock_exam_attempts 
            SET answers = ?, score = ?, violations = ?, completed_at = ?, marking_status = 'pending', is_locked = 1 
            WHERE id = ? AND user_id = ?
        ");
        $stmt->execute([json_encode($answers), $percentage, $violations, $completed_at, $attempt_id, $user_id]);
        
        $exam_locked = true;
        $awaiting_marking = true;
    } else {
        // All auto-gradable (MCQ/True-False only)
        $percentage = $total_questions > 0 ? ($auto_score / $total_questions) * 100 : 0;
        
        $stmt = $pdo->prepare("
            UPDATE mock_exam_attempts 
            SET answers = ?, score = ?, violations = ?, completed_at = ?, marking_status = 'auto_graded', is_locked = 1 
            WHERE id = ? AND user_id = ?
        ");
        $stmt->execute([json_encode($answers), $percentage, $violations, $completed_at, $attempt_id, $user_id]);
        
        $can_view_results = true;
        $exam_locked = true;
        $score = $percentage;
    }

    $submitted = true;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($current_exam['title']); ?> - NovaTech FET College</title>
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
            background-color: var(--beige);
            user-select: none;
        }
        .bg-navy { background-color: var(--navy); }
        .bg-gold { background-color: var(--gold); }
        .bg-purple { background-color: var(--purple); }
        .text-navy { color: var(--navy); }
        .text-gold { color: var(--gold); }
        .border-gold { border-color: var(--gold); }
        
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
        
        .question-card { transition: all 0.3s ease; }
        
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.5; }
        }
        
        .pulse-animation {
            animation: pulse 2s infinite;
        }
    </style>
</head>
<body>
    
    <!-- Lockdown Warning Modal -->
    <div id="lockdownWarning" class="lockdown-warning">
        <div class="bg-white rounded-xl p-8 max-w-md text-center">
            <div class="w-20 h-20 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-4">
                <i class="fas fa-exclamation-triangle text-red-600 text-3xl"></i>
            </div>
            <h2 class="text-2xl font-bold text-navy mb-3">Security Alert</h2>
            <p class="text-gray-700 mb-4" id="warningMessage">You attempted to leave the exam. This action has been logged.</p>
            <p class="text-sm text-gray-600 mb-6">Warning <span id="violationCount">1</span> of 3. After 3 violations, your exam will be auto-submitted.</p>
            <button onclick="dismissWarning()" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition">
                Return to Exam
            </button>
        </div>
    </div>

    <!-- Header -->
    <header class="bg-white shadow-md">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center space-x-4">
                    <?php if ($submitted || $exam_locked): ?>
                    <a href="course-content.php?course=<?php echo urlencode($current_exam['course_name']); ?>&tab=mock-exams" class="text-gray-600 hover:text-navy">
                        <i class="fas fa-arrow-left mr-2"></i>Back
                    </a>
                    <div class="border-l border-gray-300 h-6"></div>
                    <?php endif; ?>
                    <div>
                        <h1 class="text-xl font-bold text-navy"><?php echo htmlspecialchars($current_exam['title']); ?></h1>
                        <p class="text-sm text-gray-600"><?php echo htmlspecialchars($current_exam['course_name']); ?></p>
                    </div>
                </div>
                <div class="flex items-center space-x-4">
                    <?php if (!$submitted && !$exam_locked): ?>
                    <div id="timer" class="flex items-center space-x-2 bg-blue-50 px-4 py-2 rounded-lg">
                        <i class="fas fa-clock text-blue-600"></i>
                        <span class="text-sm font-medium text-blue-600" id="time-display">--:--</span>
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

    <!-- Main Content -->
    <div class="container mx-auto px-6 py-8 max-w-4xl">
        
        <?php if ($awaiting_marking): ?>
        <!-- Awaiting Marking Message -->
        <div class="bg-white rounded-xl shadow-2xl p-8 mb-6">
            <div class="text-center">
                <div class="w-24 h-24 bg-yellow-100 rounded-full flex items-center justify-center mx-auto mb-6 pulse-animation">
                    <i class="fas fa-hourglass-half text-yellow-600 text-4xl"></i>
                </div>
                <h2 class="text-3xl font-bold text-navy mb-3">Exam Submitted Successfully!</h2>
                <p class="text-xl text-gray-700 mb-6">
                    Your exam is currently being reviewed by your teacher.
                </p>
                
                <div class="bg-yellow-50 border-l-4 border-yellow-600 rounded-lg p-6 mb-6 text-left max-w-md mx-auto">
                    <div class="flex items-start">
                        <i class="fas fa-info-circle text-yellow-600 text-xl mr-3 mt-1"></i>
                        <div>
                            <h3 class="text-lg font-bold text-yellow-800 mb-2">What Happens Next?</h3>
                            <ul class="text-sm text-yellow-700 space-y-2">
                                <li><i class="fas fa-check-circle mr-2"></i>Your teacher will review and mark your exam</li>
                                <li><i class="fas fa-bell mr-2"></i>You'll receive a notification when marking is complete</li>
                                <li><i class="fas fa-eye mr-2"></i>You can then view your detailed results and feedback</li>
                                <li><i class="fas fa-lock mr-2"></i>Exam is locked until marking is complete</li>
                            </ul>
                        </div>
                    </div>
                </div>
                
                <p class="text-sm text-gray-600 mb-6">
                    <i class="fas fa-clock mr-2"></i>
                    Submitted: <?php echo date('F j, Y \a\t g:i A', strtotime($latest_attempt['completed_at'])); ?>
                </p>
                
                <div class="flex gap-4 justify-center">
                    <a href="student-dashboard.php" class="bg-purple text-white px-8 py-3 rounded-lg hover:bg-indigo-700 transition text-lg font-semibold">
                        <i class="fas fa-home mr-2"></i>Go to Dashboard
                    </a>
                    <a href="course-content.php?course=<?php echo urlencode($current_exam['course_name']); ?>&tab=mock-exams" class="bg-navy text-white px-8 py-3 rounded-lg hover:bg-opacity-90 transition text-lg font-semibold">
                        <i class="fas fa-book mr-2"></i>Back to Course
                    </a>
                </div>
            </div>
        </div>
        
        <?php elseif ($submitted && $can_view_results): ?>
        
        <!-- Results Summary (Auto-graded or Graded) -->
        <div class="bg-white rounded-xl shadow-lg p-8 mb-6">
            <div class="text-center">
                <div class="w-20 h-20 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-4">
                    <i class="fas fa-check-circle text-green-600 text-3xl"></i>
                </div>
                <h2 class="text-2xl font-bold text-navy mb-2">Exam Completed!</h2>
                
                <?php if ($current_exam['marking_type'] === 'auto' && !isset($latest_attempt['final_score'])): ?>
                <p class="text-gray-600 mb-4">Your exam has been automatically graded.</p>
                
                <div class="text-5xl font-bold text-purple mb-2">
                    <?php echo number_format($latest_attempt['score'], 1); ?>%
                </div>
                <p class="text-xl text-gray-700 mb-4">Final Score</p>
                <?php else: ?>
                <p class="text-gray-600 mb-4">Your exam has been marked by your teacher.</p>
                
                <div class="text-5xl font-bold text-purple mb-2">
                    <?php echo isset($latest_attempt['final_score']) ? number_format($latest_attempt['final_score'], 1) : number_format($latest_attempt['score'], 1); ?>%
                </div>
                <p class="text-xl text-gray-700 mb-4">Final Score</p>
                <?php endif; ?>
                
                <p class="text-sm text-gray-600 mt-4">Completed at: <?php echo date('F j, Y \a\t g:i A', strtotime($latest_attempt['completed_at'])); ?></p>
                
                <?php if ($latest_attempt['graded_at']): ?>
                <p class="text-sm text-gray-600">Graded at: <?php echo date('F j, Y \a\t g:i A', strtotime($latest_attempt['graded_at'])); ?></p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Action Buttons -->
        <div class="mt-8 flex justify-center gap-4">
            <a href="course-content.php?course=<?php echo urlencode($current_exam['course_name']); ?>&tab=mock-exams" class="bg-gray-200 text-gray-700 px-6 py-3 rounded-lg hover:bg-gray-300 transition">
                <i class="fas fa-arrow-left mr-2"></i>Back to Course
            </a>
            <a href='student_mock_exam_results.php?attempt_id=<?php echo $latest_attempt['id']; ?>' class='bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition'>
                <i class="fas fa-eye mr-2"></i>View Detailed Results
            </a>
        </div>

        <?php elseif (!$submitted && !$exam_locked): ?>
        
        <!-- Lockdown Notice -->
        <div class="bg-red-50 border-l-4 border-red-600 rounded-lg p-6 mb-6" id="lockdownNotice">
            <div class="flex items-start">
                <i class="fas fa-lock text-red-600 text-xl mr-3 mt-1"></i>
                <div>
                    <h3 class="text-lg font-bold text-red-800 mb-2">Exam Lockdown Mode Active</h3>
                    <ul class="text-sm text-red-700 space-y-1">
                        <li><i class="fas fa-ban mr-2"></i>Do not switch tabs or minimize the browser</li>
                        <li><i class="fas fa-ban mr-2"></i>Do not open new windows or tabs</li>
                        <li><i class="fas fa-ban mr-2"></i>Do not use the back button</li>
                        <li><i class="fas fa-exclamation-circle mr-2"></i>3 violations will auto-submit your exam</li>
                        <li><i class="fas fa-info-circle mr-2"></i>All activity is being monitored and logged</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Exam Instructions -->
        <div class="bg-white rounded-xl shadow-lg p-6 mb-6" id="instructionsCard">
            <div class="flex items-start">
                <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center mr-4 flex-shrink-0">
                    <i class="fas fa-info-circle text-blue-600 text-xl"></i>
                </div>
                <div class="flex-1">
                    <h2 class="text-lg font-bold text-navy mb-2">Exam Instructions</h2>
                    <?php if (!empty($current_exam['description'])): ?>
                    <p class="text-gray-700 mb-3"><?php echo nl2br(htmlspecialchars($current_exam['description'])); ?></p>
                    <?php endif; ?>
                    <ul class="text-sm text-gray-600 space-y-1 mb-4">
                        <li><i class="fas fa-check text-green-600 mr-2"></i>Total Questions: <?php echo $total_questions; ?></li>
                        <li><i class="fas fa-check text-green-600 mr-2"></i>Duration: <?php echo $current_exam['duration']; ?> minutes</li>
                        <li><i class="fas fa-check text-green-600 mr-2"></i>Answer all questions before submitting</li>
                        <li><i class="fas fa-check text-green-600 mr-2"></i>Timer will count down automatically</li>
                        <li><i class="fas fa-check text-green-600 mr-2"></i>Exam will auto-submit when time expires</li>
                        <?php 
                        // Check if exam has short answer questions
                        $has_short_answer = false;
                        foreach ($questions as $q) {
                            if ($q['type'] === 'short_answer') {
                                $has_short_answer = true;
                                break;
                            }
                        }
                        if ($has_short_answer || $current_exam['marking_type'] === 'teacher'): 
                        ?>
                        <li><i class="fas fa-info-circle text-blue-600 mr-2"></i>This exam contains questions that require teacher marking - results will be available after review</li>
                        <?php endif; ?>
                        <li><i class="fas fa-exclamation-triangle text-red-600 mr-2"></i><strong>Once submitted, the exam cannot be retaken</strong></li>
                    </ul>
                    <button onclick="startExam()" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition">
                        <i class="fas fa-play mr-2"></i>Start Exam (Enter Fullscreen)
                    </button>
                </div>
            </div>
        </div>

        <!-- Exam Form -->
        <form id="exam-form" action="mock-exams.php?exam_id=<?php echo $exam_id; ?>" method="POST" style="display: none;">
            <input type="hidden" name="attempt_id" value="<?php echo $attempt_id; ?>">
            <input type="hidden" name="exam_id" value="<?php echo $exam_id; ?>">
            <input type="hidden" name="violations" id="violationsInput" value="0">
            
            <div class="space-y-6">
                <?php foreach ($questions as $index => $q): ?>
                <div class="bg-white rounded-xl shadow-lg p-6 question-card">
                    <div class="flex items-start mb-4">
                        <div class="w-8 h-8 bg-purple text-white rounded-full flex items-center justify-center mr-3 flex-shrink-0 font-bold">
                            <?php echo $index + 1; ?>
                        </div>
                        <div class="flex-1">
                            <h3 class="font-semibold text-navy text-lg">
                                <?php echo htmlspecialchars($q['question']); ?>
                                <?php if (isset($q['marks'])): ?>
                                <span class="text-sm text-gray-500 ml-2">(<?php echo $q['marks']; ?> mark<?php echo $q['marks'] > 1 ? 's' : ''; ?>)</span>
                                <?php endif; ?>
                            </h3>
                        </div>
                    </div>

                    <div class="ml-11">
                        <?php if ($q['type'] == 'multiple_choice'): ?>
                        <div class="space-y-2">
                            <?php foreach ($q['options'] as $opt_index => $option): ?>
                            <label class="flex items-center p-3 border border-gray-300 rounded-lg hover:bg-gray-50 cursor-pointer transition">
                                <input type="radio" name="answers[<?php echo $index; ?>]" value="<?php echo $opt_index; ?>" class="mr-3" required>
                                <span><?php echo htmlspecialchars($option); ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <?php elseif ($q['type'] == 'true_false'): ?>
                        <div class="space-y-2">
                            <label class="flex items-center p-3 border border-gray-300 rounded-lg hover:bg-gray-50 cursor-pointer transition">
                                <input type="radio" name="answers[<?php echo $index; ?>]" value="true" class="mr-3" required>
                                <span>True</span>
                            </label>
                            <label class="flex items-center p-3 border border-gray-300 rounded-lg hover:bg-gray-50 cursor-pointer transition">
                                <input type="radio" name="answers[<?php echo $index; ?>]" value="false" class="mr-3" required>
                                <span>False</span>
                            </label>
                        </div>
                        <?php else: // short_answer ?>
                        <textarea name="answers[<?php echo $index; ?>]" rows="5" class="w-full p-3 border border-gray-300 rounded-lg" placeholder="Your answer here..." required></textarea>
                        <p class="text-xs text-gray-500 mt-2">
                            <i class="fas fa-info-circle mr-1"></i>This question will be marked by your teacher
                        </p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="mt-8 flex justify-end">
                <button type="submit" class="bg-purple text-white px-8 py-3 rounded-lg hover:bg-indigo-700 transition text-lg font-semibold">
                    <i class="fas fa-check-circle mr-2"></i>Submit Exam
                </button>
            </div>
        </form>

        <?php endif; ?>
    </div>

    <script>
        // Lockdown System Variables
        let violations = 0;
        const MAX_VIOLATIONS = 3;
        let examStarted = false;
        let warningActive = false;
        let timeLeft = <?php echo $time_remaining; ?>;

        // Disable right-click context menu
        document.addEventListener('contextmenu', e => e.preventDefault());

        // Block dangerous keyboard shortcuts
        document.addEventListener('keydown', function(e) {
            if (!examStarted) return;
            
            // Block Ctrl/Cmd shortcuts
            if ((e.ctrlKey || e.metaKey) && (
                e.key === 't' || // New tab
                e.key === 'n' || // New window
                e.key === 'w' || // Close tab
                e.key === 'r' || // Refresh
                e.key === 'p' || // Print
                e.key === 's' || // Save
                e.key === 'c' || // Copy
                e.key === 'v' || // Paste
                e.key === 'x' || // Cut
                e.key === 'u'    // View source
            )) {
                e.preventDefault();
                logViolation('Attempted to use keyboard shortcut: Ctrl+' + e.key.toUpperCase());
            }
            
            // Block F-keys except F11 (fullscreen)
            if (e.key.startsWith('F') && e.key !== 'F11') {
                e.preventDefault();
            }
        });

        // Start exam function
        function startExam() {
            const elem = document.documentElement;
            if (elem.requestFullscreen) {
                elem.requestFullscreen().then(() => {
                    examStarted = true;
                    document.getElementById('exam-form').style.display = 'block';
                    document.getElementById('lockdownNotice').style.display = 'none';
                    document.getElementById('instructionsCard').style.display = 'none';
                    
                    // Start timer
                    if (timeLeft > 0) {
                        updateTimer();
                    }
                }).catch(err => {
                    alert('Please allow fullscreen mode to start the exam.');
                    console.error('Fullscreen error:', err);
                });
            } else {
                alert('Your browser does not support fullscreen mode. Please use a modern browser.');
            }
        }

        // Timer function
        function updateTimer() {
            if (timeLeft <= 0) {
                alert('Time is up! Submitting exam...');
                document.getElementById('exam-form').submit();
                return;
            }
            const minutes = Math.floor(timeLeft / 60);
            const seconds = timeLeft % 60;
            document.getElementById('time-display').textContent = `${minutes}:${seconds < 10 ? '0' : ''}${seconds}`;
            timeLeft--;
            setTimeout(updateTimer, 1000);
        }

        // Monitor fullscreen changes
        document.addEventListener('fullscreenchange', function() {
            if (!document.fullscreenElement && examStarted && !document.getElementById('exam-form').submitted) {
                logViolation('Exited fullscreen mode');
            }
        });

        // Monitor tab/window visibility
        document.addEventListener('visibilitychange', function() {
            if (document.hidden && examStarted && !warningActive) {
                logViolation('Switched away from exam tab');
            }
        });

        // Monitor window focus
        window.addEventListener('blur', function() {
            if (examStarted && !warningActive) {
                logViolation('Switched to another window/application');
            }
        });

        // Prevent back button navigation
        history.pushState(null, null, location.href);
        window.onpopstate = function() {
            if (examStarted) {
                history.go(1);
                logViolation('Attempted to use back button');
            }
        };

        // Log security violations
        function logViolation(message) {
            violations++;
            console.log('Security Violation #' + violations + ': ' + message);
            
            // Update hidden input
            document.getElementById('violationsInput').value = violations;
            
            // Show warning modal
            warningActive = true;
            document.getElementById('lockdownWarning').classList.add('active');
            document.getElementById('warningMessage').textContent = message;
            document.getElementById('violationCount').textContent = violations;
            
            // Auto-submit if max violations reached
            if (violations >= MAX_VIOLATIONS) {
                setTimeout(() => {
                    alert('Maximum violations reached. Your exam is being submitted automatically.');
                    document.getElementById('exam-form').submit();
                }, 2000);
            }
        }

        // Dismiss warning modal
        function dismissWarning() {
            warningActive = false;
            document.getElementById('lockdownWarning').classList.remove('active');
            
            // Return to fullscreen if needed
            if (!document.fullscreenElement && examStarted) {
                const elem = document.documentElement;
                if (elem.requestFullscreen) {
                    elem.requestFullscreen();
                }
            }
        }

        // Mark form as submitted to prevent violations after submission
        const examForm = document.getElementById('exam-form');
        if (examForm) {
            examForm.addEventListener('submit', function() {
                this.submitted = true;
                examStarted = false;
            });
        }
    </script>
</body>
</html>