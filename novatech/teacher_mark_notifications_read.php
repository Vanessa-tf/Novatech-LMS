<?php
// Session configuration must come before session_start()
ini_set('session.cookie_lifetime', 86400); // 24 hours
ini_set('session.gc_maxlifetime', 86400);

session_start();
include(__DIR__ . "/includes/db.php");

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$teacher_id = $_SESSION['user_id'];

header('Content-Type: application/json');

try {
    $stmt = $pdo->prepare("
        UPDATE notifications 
        SET is_read = 1 
        WHERE user_id = ? AND is_read = 0
    ");
    $stmt->execute([$teacher_id]);
    
    echo json_encode(['success' => true]);
} catch (PDOException $e) {
    error_log("Error marking notifications as read: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Failed to mark notifications as read']);
}
?>