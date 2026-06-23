<?php
session_start();
include(__DIR__ . "/includes/db.php");

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$teacher_id = $_SESSION['user_id'];
$sender_id = $_POST['sender_id'] ?? 0;

if (!$sender_id) {
    echo json_encode(['success' => false, 'error' => 'No sender specified']);
    exit;
}

try {
    // Mark messages as read
    $stmt = $pdo->prepare("
        UPDATE direct_messages 
        SET is_read = 1 
        WHERE receiver_id = ? AND sender_id = ? AND is_read = 0
    ");
    $stmt->execute([$teacher_id, $sender_id]);
    
    echo json_encode(['success' => true, 'updated' => $stmt->rowCount()]);
    
} catch (PDOException $e) {
    error_log("Error marking messages as read: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Database error']);
}
?>