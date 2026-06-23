<?php
session_start();
include(__DIR__ . "/includes/db.php");

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    error_log("Unauthorized access attempt to send_message.php");
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$group_id = $_POST['group_id'] ?? 0;
$message = trim($_POST['message'] ?? '');
$user_id = $_SESSION['user_id'];

if (empty($group_id)) {
    error_log("Invalid group_id in send_message.php: $group_id");
    http_response_code(400);
    echo json_encode(['error' => 'Invalid group ID']);
    exit;
}

if (empty($message) && empty($_FILES['attachment']['name'])) {
    error_log("Empty message and no attachment in send_message.php for group_id: $group_id, user_id: $user_id");
    http_response_code(400);
    echo json_encode(['error' => 'Message or attachment required']);
    exit;
}

try {
    // Verify user is a member of the group
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM group_members WHERE study_group_id = :group_id AND user_id = :user_id");
    $stmt->execute(['group_id' => $group_id, 'user_id' => $user_id]);
    if ($stmt->fetchColumn() == 0) {
        error_log("User $user_id is not a member of group $group_id");
        http_response_code(403);
        echo json_encode(['error' => 'Not a member of this group']);
        exit;
    }

    $pdo->beginTransaction();
    
    // Handle file upload
    $attachment = null;
    $file_name = null;
    $original_name = null;
    
    if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = __DIR__ . '/uploads/chat_attachments/';
        $original_name = $_FILES['attachment']['name'];
        $file_ext = pathinfo($original_name, PATHINFO_EXTENSION);
        $file_name = uniqid() . '_' . time() . '.' . $file_ext;
        $upload_path = $upload_dir . $file_name;
        
        // Validate file type and size
        $allowed_types = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'pdf', 'doc', 'docx', 'txt', 'zip'];
        $max_size = 5 * 1024 * 1024; // 5MB
        
        if (!in_array(strtolower($file_ext), $allowed_types)) {
            throw new Exception('Invalid file type. Allowed: images, PDF, Word, text, ZIP');
        }
        
        if ($_FILES['attachment']['size'] > $max_size) {
            throw new Exception('File too large (max 5MB)');
        }
        
        if (move_uploaded_file($_FILES['attachment']['tmp_name'], $upload_path)) {
            $attachment = $file_name;
            error_log("File uploaded successfully: $original_name -> $file_name");
        } else {
            throw new Exception('Failed to upload file');
        }
    }
    
    // Insert message with attachment
    $stmt = $pdo->prepare("INSERT INTO messages (study_group_id, user_id, message, attachment, file_name, created_at) VALUES (:group_id, :user_id, :message, :attachment, :file_name, NOW())");
    $stmt->execute([
        'group_id' => $group_id,
        'user_id' => $user_id,
        'message' => $message,
        'attachment' => $attachment,
        'file_name' => $original_name
    ]);
    $message_id = $pdo->lastInsertId();

    // Update group last_active
    $stmt = $pdo->prepare("UPDATE study_groups SET last_active = NOW() WHERE id = :group_id");
    $stmt->execute(['group_id' => $group_id]);

    $pdo->commit();
    error_log("Message sent successfully: group_id=$group_id, user_id=$user_id, message_id=$message_id, attachment=" . ($attachment ? $attachment : 'none'));
    echo json_encode([
        'success' => true, 
        'message_id' => $message_id,
        'attachment' => $attachment,
        'file_name' => $original_name
    ]);
} catch (Exception $e) {
    $pdo->rollBack();
    error_log("Error sending message for group $group_id, user $user_id: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Failed to send message: ' . $e->getMessage()]);
}
?>