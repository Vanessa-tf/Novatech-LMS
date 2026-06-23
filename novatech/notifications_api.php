<?php
session_start();
include(__DIR__ . "/includes/db.php");
include(__DIR__ . "/includes/functions.php");

// Check if user is logged in
check_session();

// Allow both students and content developers
$allowed_roles = ['student', 'content'];
if (!in_array($_SESSION['role'], $allowed_roles)) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$user_id = $_SESSION['user_id'];

// Fetch notifications (unread first, then read, limited to 10)
try {
    $stmt = $pdo->prepare("
        SELECT id, message, type, is_read, created_at 
        FROM notifications 
        WHERE user_id = :user_id 
        ORDER BY is_read ASC, created_at DESC 
        LIMIT 10
    ");
    $stmt->execute(['user_id' => $user_id]);
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: application/json');
    echo json_encode($notifications);
} catch (PDOException $e) {
    error_log("Error fetching notifications: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Failed to fetch notifications']);
}
?>