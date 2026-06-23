<?php
// preview_mock_exam_cont_dev.php - Content Developer preview of mock exam
session_start();
require_once 'includes/db.php';
require_once 'includes/config.php';

// Check if content developer is logged in
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'content') {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$exam_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$exam_id) {
    header("Location: mock_exams_cont_dev.php");
    exit();
}

// Get user info
$display_name = isset($_SESSION['first_name']) && isset($_SESSION['last_name']) 
    ? $_SESSION['first_name'] . ' ' . $_SESSION['last_name'] 
    : ($_SESSION['user_name'] ?? 'Content Developer');
$initials = strtoupper(substr($_SESSION['first_name'] ?? 'C', 0, 1) . substr($_SESSION['last_name'] ?? 'D', 0, 1));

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
        header("Location: mock_exams_cont_dev.php");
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
        $qType = strtolower($q['type'] ?? '');
        if ($qType === 'mcq' || $qType === 'multiple_choice') {
            $mcq_count++;
        } else {
            $short_answer_count++;
        }
    }
    
} catch (PDOException $e) {
    error_log("Error fetching exam: " . $e->getMessage());
    header("Location: mock_exams_cont_dev.php");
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
            --purple: #7c3aed;
        }
        body { font-family: 'Poppins', sans-serif; }
        .bg-navy { background-color: var(--navy); }
        .bg-gold { background-color: var(--gold); }
        .bg-beige { background-color: var(--beige); }
        .bg-purple { background-color: var(--purple); }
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
        
        .sidebar { transition: all 0.3s ease; }
        @media (max-width: 768px) {
            .sidebar { position: fixed; left: -300px; z-index: 1000; height: 100vh; }
            .sidebar.active { left: 0; }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        
        @media print {
            .no-print { display: none !important; }
            body { background-color: white !important; }
            .question-card { page-break-inside: avoid; }
            .sidebar { display: none !important; }
            .md\:ml-64 { margin-left: 0 !important; }
        }
    </style>
</head>
<body class="bg-beige">
    <div class="overlay" id="overlay"></div>
    
    <!-- Sidebar -->
    <div class="sidebar bg-navy text-white w-64 fixed h-screen overflow-y-auto no-print" id="sidebar">
        <div class="p-6">
            <div class="flex items-center justify-between mb-10">
                <div class="flex items-center">
                    <img src="Images/ChatGPT Image Sep 15, 2025, 08_43_22 PM.png" alt="NovaTech Logo" class="h-10 w-auto"/>
                    <span class="ml-3 text-xl font-bold">NovaTech FET <span class="text-gold">College</span></span>
                </div>
                <button class="text-white md:hidden" id="closeSidebar"><i class="fas fa-times"></i></button>
            </div>
            <div class="mb-8 p-4 bg-white bg-opacity-10 rounded-lg">
                <div class="flex items-center">
                    <div class="w-12 h-12 bg-purple rounded-full flex items-center justify-center mr-3">
                        <span class="text-white font-bold"><?php echo htmlspecialchars($initials); ?></span>
                    </div>
                    <div>
                        <h3 class="font-semibold"><?php echo htmlspecialchars($display_name); ?></h3>
                        <p class="text-sm mt-1">Content Developer</p>
                    </div>
                </div>
            </div>
            <nav>
                <ul class="space-y-2">
                    <li><a href="content_dashboard.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-tachometer-alt mr-3"></i><span>Dashboard</span></a></li>
                    <li><a href="course_content_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-book mr-3"></i><span>Courses</span></a></li>
                    <li><a href="mock_exams_cont_dev.php" class="flex items-center p-2 rounded-lg bg-purple text-white"><i class="fas fa-file-alt mr-3"></i><span>Mock Exams</span></a></li>
                    <li><a href="study_materials_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-book-open mr-3"></i><span>Study Materials</span></a></li>
                    <li><a href="past_papers_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-file-pdf mr-3"></i><span>Past Papers</span></a></li>
                    <li><a href="settings_cont_dev.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-cog mr-3"></i><span>Settings</span></a></li>
                    <li><a href="logout.php" class="flex items-center p-2 rounded-lg hover:bg-white hover:bg-opacity-10 transition"><i class="fas fa-sign-out-alt mr-3"></i><span>Logout</span></a></li>
                </ul>
            </nav>
        </div>
    </div>

    <!-- Main Content -->
    <div class="md:ml-64">
        <header class="bg-white shadow-md no-print">
            <div class="container mx-auto px-6 py-4">
                <div class="flex items-center justify-between">
                    <button class="text-navy md:hidden" id="menuButton"><i class="fas fa-bars"></i></button>
                    <h1 class="text-xl font-bold text-navy">Mock Exam Preview</h1>
                    <div class="flex items-center space-x-4">
                        <button onclick="window.print()" class="bg-gray-500 text-white px-4 py-2 rounded-lg hover:bg-gray-600 transition">
                            <i class="fas fa-print mr-2"></i>Print
                        </button>
                        <div class="hidden md:block">
                            <div class="flex items-center">
                                <div class="w-8 h-8 bg-purple rounded-full flex items-center justify-center mr-2">
                                    <span class="text-white font-bold text-sm"><?php echo htmlspecialchars($initials); ?></span>
                                </div>
                                <span class="text-navy"><?php echo htmlspecialchars(explode(' ', $display_name)[0]); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <main class="container mx-auto px-6 py-8">
            <!-- Header -->
            <div class="bg-white rounded-xl shadow-lg p-6 mb-6 no-print">
                <div class="flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                    <div class="flex items-center">
                        <a href="mock_exams_cont_dev.php" class="mr-4 text-navy hover:text-gold transition">
                            <i class="fas fa-arrow-left text-2xl"></i>
                        </a>
                        <div>
                            <div class="flex items-center gap-2 mb-1">
                                <h1 class="text-2xl font-bold text-navy"><?php echo htmlspecialchars($exam['title']); ?></h1>
                                <span class="px-3 py-1 bg-purple-100 text-purple-800 rounded-full text-sm font-semibold">
                                    <i class="fas fa-eye mr-1"></i>Preview Mode
                                </span>
                                <span class="px-3 py-1 <?php echo $exam['is_active'] ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-800'; ?> rounded-full text-xs font-semibold">
                                    <?php echo $exam['is_active'] ? 'Active' : 'Inactive'; ?>
                                </span>
                            </div>
                            <p class="text-gray-600">
                                <i class="fas fa-book mr-1"></i>
                                <?php echo htmlspecialchars($exam['course_name']); ?>
                            </p>
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <a href="edit_mock_exam.php?id=<?php echo $exam_id; ?>" class="bg-purple text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition inline-flex items-center">
                            <i class="fas fa-edit mr-2"></i>Edit Exam
                        </a>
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
            <div class="bg-purple-50 border-l-4 border-purple-500 p-4 rounded-lg mb-6 no-print">
                <div class="flex items-start">
                    <i class="fas fa-info-circle text-purple-600 text-xl mr-3 mt-1"></i>
                    <div>
                        <h3 class="font-semibold text-navy mb-1">Content Developer Preview Mode</h3>
                        <ul class="text-sm text-gray-700 space-y-1">
                            <li>• You are viewing this exam with all correct answers highlighted</li>
                            <li>• This preview does not count as an exam attempt</li>
                            <li>• Students will see questions without answer indicators</li>
                            <li>• Time limit: <?php echo $exam['duration']; ?> minutes</li>
                            <li>• Marking type: <strong><?php echo ucfirst($exam['marking_type']); ?></strong></li>
                        </ul>
                    </div>
                </div>
            </div>
            
            <!-- Statistics Cards -->
            <div class="grid grid-cols-2 md:grid-cols-5 gap-4 mb-6 no-print">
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
                        <p class="text-sm text-gray-600">MCQ</p>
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
                
                <div class="bg-white rounded-xl shadow-lg p-4 border-l-4 border-indigo-500">
                    <div class="text-center">
                        <i class="fas fa-users text-indigo-600 text-2xl mb-2"></i>
                        <p class="text-sm text-gray-600">Attempts</p>
                        <p class="text-2xl font-bold text-navy"><?php echo $exam['attempt_count'] ?? 0; ?></p>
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
            <?php if (empty($questions)): ?>
            <div class="bg-white rounded-xl shadow-lg p-12 text-center">
                <div class="text-gray-400 mb-4"><i class="fas fa-question-circle text-6xl"></i></div>
                <h3 class="text-xl font-semibold text-gray-600 mb-2">No Questions Added</h3>
                <p class="text-gray-500 mb-4">This exam doesn't have any questions yet.</p>
                <a href="edit_mock_exam.php?id=<?php echo $exam_id; ?>" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition inline-flex items-center">
                    <i class="fas fa-plus mr-2"></i>Add Questions
                </a>
            </div>
            <?php else: ?>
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
                            
                            foreach ($options as $index => $option): 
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
            <?php endif; ?>
            
            <!-- Summary Footer -->
            <div class="bg-white rounded-xl shadow-lg p-6 mt-6">
                <div class="grid grid-cols-1 md:grid-cols-4 gap-6 text-center">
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
                    <div>
                        <p class="text-gray-600 text-sm mb-1">Student Attempts</p>
                        <p class="text-3xl font-bold text-navy"><?php echo $exam['attempt_count'] ?? 0; ?></p>
                    </div>
                </div>
                
                <div class="mt-6 flex flex-col md:flex-row gap-3 justify-center no-print">
                    <a href="mock_exams_cont_dev.php" class="bg-gray-500 text-white px-6 py-3 rounded-lg hover:bg-gray-600 transition inline-flex items-center justify-center">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Mock Exams
                    </a>
                    <a href="edit_mock_exam.php?id=<?php echo $exam_id; ?>" class="bg-purple text-white px-6 py-3 rounded-lg hover:bg-indigo-700 transition inline-flex items-center justify-center">
                        <i class="fas fa-edit mr-2"></i>Edit This Exam
                    </a>
                </div>
            </div>
        </main>
    </div>

    <script>
        const menuButton = document.getElementById('menuButton');
        const sidebar = document.querySelector('.sidebar');
        const overlay = document.getElementById('overlay');
        
        if (menuButton && sidebar && overlay) {
            menuButton.addEventListener('click', () => {
                sidebar.classList.add('active');
                overlay.classList.add('active');
            });
            
            document.getElementById('closeSidebar').addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
            
            overlay.addEventListener('click', () => {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            });
        }
    </script>
</body>
</html>