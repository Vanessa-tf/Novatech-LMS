<?php
// preview_mock_exam.php - Teacher preview of mock exam questions (Fixed for Database)
session_start();
require_once 'includes/db.php';
require_once 'includes/config.php';

// Check if teacher is logged in
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit();
}

$teacher_id = $_SESSION['user_id'];
$exam_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$exam_id) {
    header("Location: assignments.php");
    exit();
}

// Get teacher info
$teacher_name = isset($_SESSION['first_name']) && isset($_SESSION['last_name']) 
    ? $_SESSION['first_name'] . ' ' . $_SESSION['last_name'] 
    : ($_SESSION['user_name'] ?? 'Teacher');
$initials = strtoupper(substr($_SESSION['first_name'] ?? 'T', 0, 1) . substr($_SESSION['last_name'] ?? '', 0, 1));

// Initialize database
$database = new Database();
$conn = $database->getConnection();

// Fetch mock exam details
try {
    $stmt = $conn->prepare("
        SELECT me.*, c.course_name,
        COUNT(DISTINCT mea.id) as attempt_count,
        AVG(mea.score) as avg_score
        FROM mock_exams me
        LEFT JOIN courses c ON me.course_id = c.id
        LEFT JOIN mock_exam_attempts mea ON me.id = mea.exam_id
        WHERE me.id = :exam_id
        GROUP BY me.id
    ");
    $stmt->execute([':exam_id' => $exam_id]);
    $exam = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$exam) {
        header("Location: assignments.php");
        exit();
    }
    
    // Decode questions
    $questions = json_decode($exam['questions'], true);
    if (!is_array($questions)) {
        $questions = [];
    }
    
    // Calculate statistics
    $total_questions = count($questions);
    $total_marks = 0;
    $mcq_count = 0;
    $short_answer_count = 0;
    
    foreach ($questions as $q) {
        $total_marks += (int)($q['marks'] ?? 1);
        // Handle both "mcq" and "multiple_choice" types
        $qType = strtolower($q['type'] ?? '');
        if ($qType === 'mcq' || $qType === 'multiple_choice') {
            $mcq_count++;
        } else {
            $short_answer_count++;
        }
    }
    
} catch (PDOException $e) {
    error_log("Error fetching exam: " . $e->getMessage());
    header("Location: assignments.php");
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Preview Exam - <?php echo htmlspecialchars($exam['title']); ?></title>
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
        .question-card:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
        
        .correct-option { background-color: #d1fae5; border: 2px solid #059669; }
        
        @media print {
            .no-print { display: none !important; }
            body { background-color: white !important; }
            .question-card { page-break-inside: avoid; }
        }
    </style>
</head>
<body class="bg-beige">
    <div class="min-h-screen py-8">
        <div class="container mx-auto px-4 max-w-5xl">
            <!-- Header -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-6 no-print">
                <div class="flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                    <div class="flex items-center">
                        <a href="assignments.php" class="mr-4 text-navy hover:text-gold transition">
                            <i class="fas fa-arrow-left text-2xl"></i>
                        </a>
                        <div>
                            <div class="flex items-center gap-2 mb-1">
                                <h1 class="text-2xl font-bold text-navy"><?php echo htmlspecialchars($exam['title']); ?></h1>
                                <span class="px-3 py-1 bg-purple-100 text-purple-800 rounded-full text-sm font-semibold">
                                    <i class="fas fa-eye mr-1"></i>Preview Mode
                                </span>
                            </div>
                            <p class="text-gray-600">
                                <i class="fas fa-book mr-1"></i>
                                <?php echo htmlspecialchars($exam['course_name']); ?>
                            </p>
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <a href="view_mock_exam_results.php?id=<?php echo $exam_id; ?>" class="bg-blue-500 text-white px-4 py-2 rounded-lg hover:bg-blue-600 transition inline-flex items-center">
                            <i class="fas fa-chart-bar mr-2"></i>View Results
                        </a>
                        <button onclick="window.print()" class="bg-gray-500 text-white px-4 py-2 rounded-lg hover:bg-gray-600 transition">
                            <i class="fas fa-print mr-2"></i>Print
                        </button>
                    </div>
                </div>
            </div>
            
            <!-- Print Header -->
            <div class="hidden print:block mb-6">
                <div class="text-center border-b-2 border-navy pb-4 mb-4">
                    <h1 class="text-3xl font-bold text-navy"><?php echo htmlspecialchars($exam['title']); ?></h1>
                    <p class="text-lg text-gray-600 mt-2"><?php echo htmlspecialchars($exam['course_name']); ?></p>
                    <p class="text-sm text-gray-500 mt-1">Duration: <?php echo $exam['duration']; ?> minutes | Total Marks: <?php echo $total_marks; ?></p>
                </div>
            </div>
            
            <!-- Info Banner -->
            <div class="bg-blue-50 border-l-4 border-blue-500 p-4 rounded-lg mb-6 no-print">
                <div class="flex items-start">
                    <i class="fas fa-info-circle text-blue-600 text-xl mr-3 mt-1"></i>
                    <div>
                        <h3 class="font-semibold text-navy mb-1">Teacher Preview Mode</h3>
                        <ul class="text-sm text-gray-700 space-y-1">
                            <li>• You are viewing this exam as a teacher - correct answers are highlighted</li>
                            <li>• This preview does not count as an exam attempt</li>
                            <li>• Students will see questions without answer indicators</li>
                            <li>• Time limit: <?php echo $exam['duration']; ?> minutes</li>
                        </ul>
                    </div>
                </div>
            </div>
            
            <!-- Statistics Cards -->
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6 no-print">
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-purple-500">
                    <div class="text-center">
                        <i class="fas fa-list-ol text-purple-600 text-2xl mb-2"></i>
                        <p class="text-sm text-gray-600">Questions</p>
                        <p class="text-2xl font-bold text-navy"><?php echo $total_questions; ?></p>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-blue-500">
                    <div class="text-center">
                        <i class="fas fa-check-circle text-blue-600 text-2xl mb-2"></i>
                        <p class="text-sm text-gray-600">Auto-graded</p>
                        <p class="text-2xl font-bold text-navy"><?php echo $mcq_count; ?></p>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-orange-500">
                    <div class="text-center">
                        <i class="fas fa-pen text-orange-600 text-2xl mb-2"></i>
                        <p class="text-sm text-gray-600">Short Answer</p>
                        <p class="text-2xl font-bold text-navy"><?php echo $short_answer_count; ?></p>
                    </div>
                </div>
                
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-green-500">
                    <div class="text-center">
                        <i class="fas fa-star text-green-600 text-2xl mb-2"></i>
                        <p class="text-sm text-gray-600">Total Marks</p>
                        <p class="text-2xl font-bold text-navy"><?php echo $total_marks; ?></p>
                    </div>
                </div>
            </div>
            
            <!-- Exam Description -->
            <?php if (!empty($exam['description'])): ?>
            <div class="bg-white rounded-xl shadow-lg p-6 mb-6">
                <h2 class="text-lg font-bold text-navy mb-3">
                    <i class="fas fa-align-left text-gold mr-2"></i>Exam Description
                </h2>
                <p class="text-gray-700"><?php echo nl2br(htmlspecialchars($exam['description'])); ?></p>
            </div>
            <?php endif; ?>
            
            <!-- Questions -->
            <div class="space-y-6">
                <?php 
                $question_number = 1;
                foreach ($questions as $question): 
                    $question_marks = (int)($question['marks'] ?? 1);
                    $qType = strtolower($question['type'] ?? '');
                    $isMCQ = ($qType === 'mcq' || $qType === 'multiple_choice');
                ?>
                <div class="bg-white rounded-xl shadow-lg p-6 question-card <?php echo $isMCQ ? 'mcq' : 'short-answer'; ?>">
                    <div class="flex items-start justify-between mb-4">
                        <div class="flex-1">
                            <div class="flex items-center gap-2 mb-3">
                                <span class="px-3 py-1 bg-navy text-white rounded-full text-sm font-bold">
                                    Question <?php echo $question_number; ?>
                                </span>
                                <span class="px-3 py-1 <?php echo $isMCQ ? 'bg-blue-100 text-blue-800' : 'bg-orange-100 text-orange-800'; ?> rounded-full text-xs font-semibold">
                                    <i class="fas fa-<?php echo $isMCQ ? 'check-circle' : 'pen'; ?> mr-1"></i>
                                    <?php echo $isMCQ ? 'Multiple Choice' : 'Short Answer'; ?>
                                </span>
                            </div>
                            <p class="text-navy font-semibold text-lg"><?php echo htmlspecialchars($question['question']); ?></p>
                        </div>
                        <span class="ml-4 px-3 py-1 bg-gold text-navy rounded-full text-sm font-bold whitespace-nowrap">
                            <?php echo $question_marks; ?> <?php echo $question_marks === 1 ? 'mark' : 'marks'; ?>
                        </span>
                    </div>
                    
                    <?php if ($isMCQ): ?>
                        <!-- Multiple Choice Options -->
                        <div class="space-y-2">
                            <?php 
                            $options = $question['options'] ?? [];
                            $correct_answer = $question['correct_answer'] ?? null;
                            
                            // Handle array options (indexed 0,1,2,3)
                            foreach ($options as $index => $option): 
                                // Correct answer could be integer index or string
                                $is_correct = ($correct_answer == $index || $correct_answer === $index);
                            ?>
                            <div class="p-3 rounded-lg border-2 <?php echo $is_correct ? 'correct-option' : 'border-gray-200'; ?> transition">
                                <div class="flex items-center">
                                    <span class="font-bold mr-3 text-navy"><?php echo chr(65 + $index); ?>.</span>
                                    <span class="flex-1"><?php echo htmlspecialchars($option); ?></span>
                                    <?php if ($is_correct): ?>
                                        <div class="flex items-center">
                                            <i class="fas fa-check-circle text-green-600 text-xl mr-2"></i>
                                            <span class="text-green-700 font-semibold text-sm">Correct Answer</span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <!-- Short Answer -->
                        <div class="mt-4">
                            <div class="bg-gray-50 border-2 border-gray-300 rounded-lg p-4 mb-3">
                                <p class="text-sm text-gray-600 italic">
                                    <i class="fas fa-pen-fancy text-orange-600 mr-1"></i>
                                    Students will type their answer here. This question requires manual marking.
                                </p>
                            </div>
                            
                            <?php if (!empty($question['answer_key'])): ?>
                            <div class="bg-green-50 border-l-4 border-green-500 p-4 rounded">
                                <h4 class="font-semibold text-green-800 mb-2">
                                    <i class="fas fa-key mr-1"></i>Answer Key / Marking Guide:
                                </h4>
                                <p class="text-green-900 whitespace-pre-wrap"><?php echo htmlspecialchars($question['answer_key']); ?></p>
                            </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <?php 
                $question_number++;
                endforeach; 
                ?>
            </div>
            
            <!-- Summary Footer -->
            <div class="bg-white rounded-xl shadow-lg p-6 mt-6">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-6 text-center">
                    <div>
                        <p class="text-gray-600 text-sm mb-1">Total Questions</p>
                        <p class="text-3xl font-bold text-navy"><?php echo $total_questions; ?></p>
                    </div>
                    <div>
                        <p class="text-gray-600 text-sm mb-1">Total Marks</p>
                        <p class="text-3xl font-bold text-navy"><?php echo $total_marks; ?></p>
                    </div>
                    <div>
                        <p class="text-gray-600 text-sm mb-1">Duration</p>
                        <p class="text-3xl font-bold text-navy"><?php echo $exam['duration']; ?> min</p>
                    </div>
                </div>
                
                <div class="mt-6 flex flex-col md:flex-row gap-3 justify-center no-print">
                    <a href="assignments.php" class="bg-gray-500 text-white px-6 py-3 rounded-lg hover:bg-gray-600 transition inline-flex items-center justify-center">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Assignments
                    </a>
                    <a href="view_mock_exam_results.php?id=<?php echo $exam_id; ?>" class="bg-blue-500 text-white px-6 py-3 rounded-lg hover:bg-blue-600 transition inline-flex items-center justify-center">
                        <i class="fas fa-chart-bar mr-2"></i>View Student Results (<?php echo $exam['attempt_count'] ?? 0; ?>)
                    </a>
                </div>
            </div>
        </div>
    </div>
</body>
</html>