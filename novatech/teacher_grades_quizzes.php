<?php
// teacher_grade_quizzes.php - Teacher grades short answer questions
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'includes/config.php';
require_once 'includes/db.php';

// Check if user is teacher/content developer
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'teacher') {
    header('Location: login.php');
    exit;
}


$flash = null;

// Handle grading submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'grade') {
    $attempt_id = (int)$_POST['attempt_id'];
    $short_answer_marks = $_POST['short_answer_marks'] ?? [];
    $feedback = $_POST['feedback'] ?? [];
    
    // Get the attempt
    $stmt = $pdo->prepare("SELECT * FROM quiz_attempts WHERE id = ?");
    $stmt->execute([$attempt_id]);
    $attempt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($attempt) {
        // Calculate total short answer score
        $short_answer_score = array_sum($short_answer_marks);
        $total_score = $attempt['mcq_score'] + $short_answer_score;
        
        // Store feedback as JSON
        $feedback_json = json_encode($feedback);
        
        // Update attempt
        $stmt = $pdo->prepare("
            UPDATE quiz_attempts 
            SET short_answer_score = ?, 
                total_score = ?, 
                status = 'graded',
                graded_at = NOW(),
                graded_by = ?,
                teacher_feedback = ?
            WHERE id = ?
        ");
        
        $result = $stmt->execute([
            $short_answer_score,
            $total_score,
            $_SESSION['user_id'],
            $feedback_json,
            $attempt_id
        ]);
        
        if ($result) {
            $flash = ['text' => 'Quiz graded successfully!', 'type' => 'success'];
        } else {
            $flash = ['text' => 'Error grading quiz. Please try again.', 'type' => 'error'];
        }
    }
}

// Get filter parameters
$filter_course = $_GET['course_id'] ?? '';
$filter_status = $_GET['status'] ?? 'pending';

// Build query with filters
$query = "
    SELECT 
        qa.*,
        s.first_name,
        s.surname,
        s.email,
        cc.title as quiz_title,
        cc.quiz_content,
        c.course_name,
        c.id as course_id
    FROM quiz_attempts qa
    JOIN students s ON qa.student_id = s.id
    JOIN course_content cc ON qa.quiz_id = cc.id
    JOIN courses c ON qa.course_id = c.id
    WHERE 1=1
";

$params = [];

if ($filter_status === 'pending') {
    $query .= " AND qa.status = 'pending'";
} elseif ($filter_status === 'graded') {
    $query .= " AND qa.status = 'graded'";
}

if (!empty($filter_course)) {
    $query .= " AND qa.course_id = ?";
    $params[] = $filter_course;
}

$query .= " ORDER BY qa.submitted_at DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$quiz_attempts = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get all courses for filter
$stmt = $pdo->query("SELECT * FROM courses ORDER BY course_name");
$all_courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate statistics
$stmt = $pdo->query("SELECT COUNT(*) as count FROM quiz_attempts WHERE status = 'pending'");
$pending_count = $stmt->fetch()['count'];

$stmt = $pdo->query("SELECT COUNT(*) as count FROM quiz_attempts WHERE status = 'graded'");
$graded_count = $stmt->fetch()['count'];

$stmt = $pdo->query("SELECT COUNT(*) as count FROM quiz_attempts");
$total_count = $stmt->fetch()['count'];

$display_name = $_SESSION['first_name'] . ' ' . $_SESSION['last_name'];
$initials = strtoupper(substr($_SESSION['first_name'], 0, 1) . substr($_SESSION['last_name'], 0, 1));
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Grade Quizzes - Teacher Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .bg-navy { background-color: #1e3a6c; }
        .bg-purple { background-color: #7c3aed; }
        .bg-beige { background-color: #f5f5dc; }
        .text-navy { color: #1e3a6c; }
        .answer-box {
            background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 100%);
            border-left: 4px solid #3b82f6;
        }
    </style>
</head>
<body class="bg-beige">
    <!-- Header -->
    <header class="bg-white shadow-md">
        <div class="container mx-auto px-6 py-4">
            <div class="flex items-center justify-between">
                <div class="flex items-center space-x-4">
                    <a href="content_dashboard.php" class="text-gray-600 hover:text-navy">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Dashboard
                    </a>
                    <div class="border-l border-gray-300 h-6"></div>
                    <h1 class="text-xl font-bold text-navy">Grade Student Quizzes</h1>
                </div>
                <div class="flex items-center space-x-4">
                    <div class="bg-purple text-white px-4 py-2 rounded-lg">
                        <i class="fas fa-clipboard-check mr-2"></i>
                        <?php echo $pending_count; ?> Pending
                    </div>
                    <div class="w-8 h-8 bg-purple rounded-full flex items-center justify-center">
                        <span class="text-white font-bold text-sm"><?php echo htmlspecialchars($initials); ?></span>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <main class="container mx-auto px-6 py-8">
        <?php if ($flash): ?>
        <div class="mb-6 p-4 rounded-lg <?php echo $flash['type'] === 'error' ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'; ?>">
            <i class="fas fa-<?php echo $flash['type'] === 'error' ? 'exclamation-circle' : 'check-circle'; ?> mr-2"></i>
            <?php echo htmlspecialchars($flash['text']); ?>
        </div>
        <?php endif; ?>

        <!-- Statistics Cards -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-orange-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-clock text-orange-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $pending_count; ?></h3>
                <p class="text-gray-600">Pending Review</p>
            </div>
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-check-circle text-green-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $graded_count; ?></h3>
                <p class="text-gray-600">Graded</p>
            </div>
            <div class="bg-white rounded-xl shadow-lg p-6 text-center">
                <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <i class="fas fa-clipboard-list text-blue-600 text-xl"></i>
                </div>
                <h3 class="text-2xl font-bold text-navy"><?php echo $total_count; ?></h3>
                <p class="text-gray-600">Total Submissions</p>
            </div>
        </div>

        <!-- Filters -->
        <div class="bg-white rounded-xl shadow-lg p-6 mb-8">
            <form method="GET" class="flex flex-wrap gap-4">
                <select name="status" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                    <option value="pending" <?php echo $filter_status === 'pending' ? 'selected' : ''; ?>>Pending Only</option>
                    <option value="graded" <?php echo $filter_status === 'graded' ? 'selected' : ''; ?>>Graded Only</option>
                    <option value="all" <?php echo $filter_status === 'all' ? 'selected' : ''; ?>>All Submissions</option>
                </select>
                
                <select name="course_id" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent">
                    <option value="">All Courses</option>
                    <?php foreach ($all_courses as $course): ?>
                    <option value="<?php echo $course['id']; ?>" <?php echo $filter_course == $course['id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($course['course_name']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                
                <button type="submit" class="bg-purple text-white px-6 py-2 rounded-lg hover:bg-indigo-700 transition">
                    <i class="fas fa-filter mr-2"></i>Apply Filters
                </button>
                
                <a href="teacher_grade_quizzes.php" class="bg-gray-200 text-gray-700 px-6 py-2 rounded-lg hover:bg-gray-300 transition">
                    <i class="fas fa-redo mr-2"></i>Reset
                </a>
            </form>
        </div>

        <!-- Quiz Submissions -->
        <?php if (empty($quiz_attempts)): ?>
        <div class="bg-white rounded-xl shadow-lg p-12 text-center">
            <i class="fas fa-check-circle text-green-500 text-6xl mb-4"></i>
            <h2 class="text-2xl font-bold text-navy mb-2">
                <?php if ($filter_status === 'pending'): ?>
                All Caught Up!
                <?php else: ?>
                No Quiz Submissions Found
                <?php endif; ?>
            </h2>
            <p class="text-gray-600">
                <?php if ($filter_status === 'pending'): ?>
                No pending quiz submissions to grade at the moment.
                <?php else: ?>
                Try adjusting your filters to see more results.
                <?php endif; ?>
            </p>
        </div>
        <?php else: ?>
        
        <div class="grid grid-cols-1 gap-6">
            <?php foreach ($quiz_attempts as $attempt): ?>
            <?php
                $questions = json_decode($attempt['quiz_content'], true);
                $student_answers = json_decode($attempt['answers'], true);
                
                // Calculate total possible marks
                $total_marks = 0;
                $mcq_marks = 0;
                $short_answer_marks = 0;
                
                foreach ($questions as $q) {
                    $total_marks += ($q['marks'] ?? 1);
                    if ($q['type'] === 'multiple_choice') {
                        $mcq_marks += ($q['marks'] ?? 1);
                    } else {
                        $short_answer_marks += ($q['marks'] ?? 1);
                    }
                }
            ?>
            
            <div class="bg-white rounded-xl shadow-lg p-6">
                <!-- Header -->
                <div class="flex justify-between items-start mb-6 pb-4 border-b">
                    <div>
                        <div class="flex items-center space-x-2 mb-2">
                            <h2 class="text-xl font-bold text-navy"><?php echo htmlspecialchars($attempt['quiz_title']); ?></h2>
                            <?php if ($attempt['status'] === 'graded'): ?>
                            <span class="px-3 py-1 bg-green-100 text-green-800 text-xs rounded-full">
                                <i class="fas fa-check-circle mr-1"></i>Graded
                            </span>
                            <?php else: ?>
                            <span class="px-3 py-1 bg-orange-100 text-orange-800 text-xs rounded-full">
                                <i class="fas fa-clock mr-1"></i>Pending
                            </span>
                            <?php endif; ?>
                        </div>
                        <p class="text-sm text-gray-600">
                            <i class="fas fa-book mr-1"></i><?php echo htmlspecialchars($attempt['course_name']); ?>
                        </p>
                    </div>
                    <div class="text-right">
                        <p class="font-semibold text-navy text-lg">
                            <?php echo htmlspecialchars($attempt['first_name'] . ' ' . $attempt['surname']); ?>
                        </p>
                        <p class="text-sm text-gray-600"><?php echo htmlspecialchars($attempt['email']); ?></p>
                        <p class="text-xs text-gray-500 mt-1">
                            <i class="fas fa-calendar-alt mr-1"></i>
                            <?php echo date('M j, Y g:i A', strtotime($attempt['submitted_at'])); ?>
                        </p>
                    </div>
                </div>

                <!-- Score Summary -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
                    <div class="p-4 bg-blue-50 rounded-lg border-l-4 border-blue-500">
                        <p class="text-sm text-blue-600 font-medium">MCQ Score (Auto-graded)</p>
                        <p class="text-2xl font-bold text-blue-700">
                            <?php echo $attempt['mcq_score']; ?> / <?php echo $mcq_marks; ?>
                        </p>
                    </div>
                    <div class="p-4 bg-purple-50 rounded-lg border-l-4 border-purple-500">
                        <p class="text-sm text-purple-600 font-medium">Short Answer Score</p>
                        <p class="text-2xl font-bold text-purple-700">
                            <?php echo $attempt['short_answer_score'] ?? '-'; ?> / <?php echo $short_answer_marks; ?>
                        </p>
                    </div>
                    <div class="p-4 bg-green-50 rounded-lg border-l-4 border-green-500">
                        <p class="text-sm text-green-600 font-medium">Total Score</p>
                        <p class="text-2xl font-bold text-green-700">
                            <?php echo $attempt['total_score'] ?? '-'; ?> / <?php echo $total_marks; ?>
                            <?php if ($attempt['status'] === 'graded'): ?>
                            <span class="text-sm font-normal">
                                (<?php echo round(($attempt['total_score'] / $total_marks) * 100); ?>%)
                            </span>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>

                <?php if ($attempt['status'] === 'graded'): ?>
                    <!-- Already Graded - Show Results -->
                    <div class="bg-gray-50 p-4 rounded-lg mb-4">
                        <p class="text-sm text-gray-600">
                            <i class="fas fa-info-circle mr-2"></i>
                            This quiz was graded by <strong><?php echo htmlspecialchars($display_name); ?></strong> on 
                            <?php echo date('M j, Y g:i A', strtotime($attempt['graded_at'])); ?>
                        </p>
                    </div>
                    
                    <!-- Show graded answers -->
                    <div class="space-y-4">
                        <?php foreach ($questions as $index => $question): ?>
                            <?php if ($question['type'] === 'short_answer'): ?>
                            <div class="border-2 border-gray-200 rounded-lg p-4 bg-gray-50">
                                <div class="flex justify-between items-start mb-3">
                                    <h3 class="font-semibold text-navy">Question <?php echo $index + 1; ?></h3>
                                    <span class="text-sm font-medium text-green-600">
                                        Awarded: <?php echo $question['marks']; ?> / <?php echo $question['marks']; ?> marks
                                    </span>
                                </div>
                                <p class="text-gray-700 mb-3"><?php echo htmlspecialchars($question['question']); ?></p>
                                <div class="answer-box p-3 rounded">
                                    <p class="text-sm font-medium text-gray-700 mb-1">Student's Answer:</p>
                                    <p class="text-gray-800 whitespace-pre-wrap"><?php echo htmlspecialchars($student_answers[$index] ?? 'No answer provided'); ?></p>
                                </div>
                            </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    
                <?php else: ?>
                    <!-- Grading Form -->
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="action" value="grade">
                        <input type="hidden" name="attempt_id" value="<?php echo $attempt['id']; ?>">

                        <?php foreach ($questions as $index => $question): ?>
                            <?php if ($question['type'] === 'short_answer'): ?>
                            <div class="border-2 border-gray-200 rounded-lg p-4 bg-gray-50">
                                <div class="flex justify-between items-start mb-3">
                                    <div>
                                        <h3 class="font-semibold text-navy">Question <?php echo $index + 1; ?></h3>
                                        <span class="text-xs text-gray-500">Short Answer Question</span>
                                    </div>
                                    <span class="text-sm font-medium text-gray-600">Max: <?php echo $question['marks']; ?> marks</span>
                                </div>
                                
                                <div class="mb-4 p-3 bg-white rounded border border-gray-200">
                                    <p class="text-gray-700 font-medium"><?php echo htmlspecialchars($question['question']); ?></p>
                                </div>
                                
                                <div class="mb-4">
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Student's Answer:</label>
                                    <div class="answer-box p-4 rounded">
                                        <p class="text-gray-800 whitespace-pre-wrap"><?php echo htmlspecialchars($student_answers[$index] ?? 'No answer provided'); ?></p>
                                    </div>
                                </div>
                                
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Award Marks *</label>
                                        <div class="flex items-center space-x-3">
                                            <input 
                                                type="number" 
                                                name="short_answer_marks[<?php echo $index; ?>]" 
                                                min="0" 
                                                max="<?php echo $question['marks']; ?>" 
                                                step="0.5"
                                                class="w-24 p-3 border-2 border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent text-lg font-semibold"
                                                placeholder="0"
                                                required
                                            >
                                            <span class="text-lg text-gray-600">/ <?php echo $question['marks']; ?></span>
                                        </div>
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Feedback (Optional)</label>
                                        <input 
                                            type="text" 
                                            name="feedback[<?php echo $index; ?>]"
                                            class="w-full p-3 border-2 border-gray-300 rounded-lg focus:ring-2 focus:ring-purple focus:border-transparent"
                                            placeholder="e.g., Good answer, well explained"
                                        >
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>
                        <?php endforeach; ?>

                        <div class="flex justify-end space-x-4 pt-4 border-t">
                            <button type="button" onclick="if(confirm('Are you sure you want to cancel? Your grading will not be saved.')) window.location.reload();" class="bg-gray-200 text-gray-700 px-6 py-3 rounded-lg hover:bg-gray-300 transition">
                                <i class="fas fa-times mr-2"></i>Cancel
                            </button>
                            <button type="submit" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition">
                                <i class="fas fa-check mr-2"></i>Submit Grades
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </main>

    <script>
        // Auto-save functionality (optional enhancement)
        document.querySelectorAll('input[type="number"]').forEach(input => {
            input.addEventListener('change', function() {
                const max = parseFloat(this.max);
                const value = parseFloat(this.value);
                
                if (value > max) {
                    alert(`Maximum marks for this question is ${max}`);
                    this.value = max;
                } else if (value < 0) {
                    alert('Marks cannot be negative');
                    this.value = 0;
                }
            });
        });
    </script>
</body>
</html>