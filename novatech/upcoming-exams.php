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
    $stmt = $pdo->prepare("SELECT course_id FROM enrollments WHERE user_id = :user_id");
    $stmt->execute(['user_id' => $user_id]);
    $enrolled_course_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    error_log("Error fetching enrolled courses for user $user_id: " . $e->getMessage());
    header("Location: student-dashboard.php");
    exit;
}

// Fetch upcoming mock exams
$current_date = date('Y-m-d');
$stmt = $pdo->prepare("
    SELECT me.*, c.course_name 
    FROM mock_exams me 
    JOIN courses c ON me.course_id = c.id 
    WHERE me.is_active = 1 
    AND me.start_date >= :current_date 
    AND me.course_id IN (" . implode(',', array_fill(0, count($enrolled_course_ids), '?')) . ")
    ORDER BY me.start_date ASC
");
$params = array_merge([$current_date], $enrolled_course_ids);
$stmt->execute($params);
$upcoming_exams = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Upcoming Mock Exams - NovaTech FET College</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --navy: #1e3a6c;
            --gold: #fbbf24;
            --beige: #f5f5dc;
        }
        body { font-family: 'Poppins', sans-serif; background-color: var(--beige); }
        .bg-navy { background-color: var(--navy); }
        .bg-gold { background-color: var(--gold); }
        .text-navy { color: var(--navy); }
        .text-gold { color: var(--gold); }
    </style>
</head>
<body>
    <!-- Sidebar -->
    <div class="sidebar bg-navy text-white w-64 fixed h-screen overflow-y-auto" id="sidebar">
        <div class="p-6">
            <div class="flex items-center justify-between mb-10">
                <div class="flex items-center">
                    <img src="Images/ChatGPT Image Sep 15, 2025, 08_43_22 PM.png" alt="NovaTech Logo" class="h-10 w-auto"/>
                    <span class="ml-3 text-xl font-bold">NovaTech FET <span class="text-gold">College</span></span>
                </div>
                <button class="text-white md:hidden" id="closeSidebar"><i class="fas fa-times"></i></button>
            </div>
            <?php include(__DIR__ . '/includes/sidebar-nav.php'); ?>
        </div>
    </div>

    <!-- Main Content -->
    <div class="md:ml-64 p-6">
        <div class="container mx-auto max-w-4xl">
            <h1 class="text-2xl font-bold text-navy mb-6">Upcoming Mock Exams</h1>
            <div class="bg-white rounded-xl shadow-lg p-6">
                <?php if (empty($upcoming_exams)): ?>
                    <p class="text-gray-600">No upcoming mock exams available for your enrolled courses.</p>
                <?php else: ?>
                    <div class="space-y-4">
                        <?php foreach ($upcoming_exams as $exam): ?>
                            <div class="flex justify-between items-center p-3 border border-gray-200 rounded-lg">
                                <div>
                                    <h3 class="font-medium text-navy"><?php echo htmlspecialchars($exam['title']); ?></h3>
                                    <p class="text-sm text-gray-600">Course: <?php echo htmlspecialchars($exam['course_name']); ?></p>
                                    <p class="text-sm text-gray-600">Available from: <?php echo htmlspecialchars($exam['start_date']); ?></p>
                                    <p class="text-sm text-gray-600">Duration: <?php echo htmlspecialchars($exam['duration']); ?> minutes</p>
                                </div>
                                <a href="mock-exams.php?exam_id=<?php echo $exam['id']; ?>" class="text-gold hover:underline">View Exam</a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <a href="student-dashboard.php" class="text-gold hover:underline mt-4 inline-block">Back to Dashboard</a>
            </div>
        </div>
    </div>
</body>
</html>