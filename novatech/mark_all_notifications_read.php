<?php
require_once '../includes/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

$result = markAllNotificationsAsRead($conn, $_SESSION['user_id']);

echo json_encode(['success' => $result]);
?>