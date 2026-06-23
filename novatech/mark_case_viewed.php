<?php
session_start();
include(__DIR__ . "/includes/db.php");

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$teacher_id = $_SESSION['user_id'];
$case_id = $_POST['case_id'] ?? 0;

if (!$case_id) {
    echo json_encode(['success' => false, 'error' => 'No case specified']);
    exit;
}

try {
    // Update the last_viewed timestamp for this case
    $stmt = $pdo->prepare("
        UPDATE support_cases 
        SET last_viewed_by_teacher = NOW() 
        WHERE id = ? AND teacher_id = ?
    ");
    $stmt->execute([$case_id, $teacher_id]);
    
    echo json_encode(['success' => true]);
    
} catch (PDOException $e) {
    error_log("Error marking case as viewed: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Database error']);
}
?>